<?php

namespace App\Commands;

use App\Contracts\Clock;
use App\Contracts\Sleeper;
use App\Data\CompanionConfigData;
use App\Data\CompanionJobData;
use App\Enums\JobType;
use App\Exceptions\JobConflictException;
use App\Exceptions\JobNotFoundException;
use App\Exceptions\ServerRequestException;
use App\Exceptions\UnauthorizedDeviceException;
use App\Services\ActiveAgentAsk;
use App\Services\ActiveAgentRun;
use App\Services\ActiveRunBriefDraft;
use App\Services\AgentDetector;
use App\Services\AgentModelDiscovery;
use App\Services\AgentRunStarter;
use App\Services\AskAgentStarter;
use App\Services\CompanionVersion;
use App\Services\ConfigStore;
use App\Services\JobRunner;
use App\Services\KeystoneClient;
use App\Services\RunBriefDraftStarter;
use App\Services\Update\RunningJobMarker;
use App\Services\WarmAskSession;
use Carbon\CarbonImmutable;
use LaravelZero\Framework\Commands\Command;

class RunCommand extends Command
{
    public const int ACTIVE_POLL_INTERVAL_SECONDS = 2;

    public const int PERMISSION_DECISION_POLL_INTERVAL_MILLISECONDS = 500;

    public const int ASK_CHUNK_FLUSH_INTERVAL_MILLISECONDS = 300;

    public const int ACTIVE_PUMP_INTERVAL_MILLISECONDS = 100;

    private const int BASE_BACKOFF_SECONDS = 5;

    private const int MAX_BACKOFF_SECONDS = 60;

    protected $signature = 'run
        {--max-cycles= : Stop after N heartbeat cycles once idle}';

    protected $description = 'Run the companion heartbeat and job polling loop';

    private bool $shouldStop = false;

    public function handle(
        ConfigStore $configStore,
        KeystoneClient $client,
        AgentDetector $agentDetector,
        AgentModelDiscovery $modelDiscovery,
        JobRunner $jobRunner,
        AgentRunStarter $agentRunStarter,
        AskAgentStarter $askAgentStarter,
        RunBriefDraftStarter $runBriefDraftStarter,
        Sleeper $sleeper,
        Clock $clock,
        RunningJobMarker $runningJobMarker,
    ): int {
        $config = $configStore->load();

        if ($config === null) {
            $this->error('This computer is not paired yet. Run `keystone-companion pair` first.');

            return self::FAILURE;
        }

        $this->shouldStop = false;
        $this->registerSignalHandlers();

        $maxCyclesOption = $this->option('max-cycles');
        $maxCycles = is_numeric($maxCyclesOption) && (int) $maxCyclesOption > 0
            ? (int) $maxCyclesOption
            : null;

        $version = CompanionVersion::current();
        $heartbeatInterval = KeystoneClient::DEFAULT_HEARTBEAT_INTERVAL_SECONDS;
        $jobsPollInterval = KeystoneClient::DEFAULT_JOBS_POLL_INTERVAL_SECONDS;
        $consecutiveHeartbeatErrors = 0;
        $consecutiveJobsPollErrors = 0;
        $heartbeatCycles = 0;

        $activeRun = null;
        $activeAsk = null;
        $activeBriefDraft = null;
        $warmAskSession = null;
        $nextHeartbeatAt = $clock->now();
        $nextJobsPollAt = $clock->now()->addSeconds($jobsPollInterval);
        $nextRunPollAt = $clock->now();
        $nextAskPollAt = $clock->now();
        $nextAskChunkFlushAt = $clock->now();

        $this->info("Keystone Companion v{$version} connected to {$config->server}. Press Ctrl+C to stop.");

        try {
            while (true) {
                $now = $clock->now();

                if ($this->shouldStop) {
                    if ($activeRun instanceof ActiveAgentRun) {
                        $activeRun->cancelGracefully();
                    }

                    if ($activeAsk instanceof ActiveAgentAsk) {
                        $activeAsk->cancelGracefully();
                    }

                    if ($activeBriefDraft instanceof ActiveRunBriefDraft) {
                        $activeBriefDraft->cancel();
                    }

                    $modelDiscovery->stopProbe();

                    if ($warmAskSession instanceof WarmAskSession) {
                        $warmAskSession->close();
                        $warmAskSession = null;
                    }

                    if ($activeRun === null && $activeAsk === null && $activeBriefDraft === null) {
                        break;
                    }
                }

                $modelDiscovery->pump();

                if ($warmAskSession instanceof WarmAskSession && $activeAsk === null) {
                    if (! $warmAskSession->isAlive() || $warmAskSession->isExpired($now, AskAgentStarter::WARM_IDLE_TIMEOUT_SECONDS)) {
                        $warmAskSession->close();
                        $warmAskSession = null;
                    }
                }

                if ($activeRun instanceof ActiveAgentRun) {
                    try {
                        $activeRun = $this->tickActiveRun($activeRun, $config, $now, $nextRunPollAt, $clock);
                    } catch (UnauthorizedDeviceException $exception) {
                        $activeRun->cancelGracefully();
                        $activeAsk?->cancelGracefully();
                        $activeBriefDraft?->cancel();
                        $this->error($exception->getMessage());

                        return self::FAILURE;
                    } catch (ServerRequestException $exception) {
                        if ($activeRun->isDroppedByServer()) {
                            $this->warn("Agent run #{$activeRun->runId} was closed on Keystone.");
                            $activeRun = null;
                        } else {
                            $this->warn("Active run sync issue ({$exception->getMessage()}).");
                        }
                    }
                }

                if ($activeAsk instanceof ActiveAgentAsk) {
                    try {
                        $activeAsk = $this->tickActiveAsk($activeAsk, $config, $now, $nextAskPollAt, $nextAskChunkFlushAt, $clock, $warmAskSession);
                    } catch (UnauthorizedDeviceException $exception) {
                        $activeRun?->cancelGracefully();
                        $activeAsk->cancelGracefully();
                        $activeBriefDraft?->cancel();
                        $this->error($exception->getMessage());

                        return self::FAILURE;
                    } catch (ServerRequestException $exception) {
                        $this->warn("Active ask sync issue ({$exception->getMessage()}).");
                    }
                }

                if ($activeBriefDraft instanceof ActiveRunBriefDraft) {
                    try {
                        $activeBriefDraft = $this->tickActiveBriefDraft($activeBriefDraft, $client, $config);
                    } catch (UnauthorizedDeviceException $exception) {
                        $activeRun?->cancelGracefully();
                        $activeAsk?->cancelGracefully();
                        $activeBriefDraft->cancel();
                        $this->error($exception->getMessage());

                        return self::FAILURE;
                    } catch (ServerRequestException $exception) {
                        $this->warn("Active brief draft sync issue ({$exception->getMessage()}).");
                    }
                }

                if ($this->shouldStop && $activeRun === null && $activeAsk === null && $activeBriefDraft === null) {
                    break;
                }

                $now = $clock->now();

                if ($now->gte($nextHeartbeatAt)) {
                    $heartbeatCycles++;
                    $config = $configStore->load() ?? $config;

                    try {
                        $agents = $agentDetector->detect();
                        $modelDiscovery->maybeStartProbe($agents);
                        $modelDiscovery->pump();
                        $agents = $modelDiscovery->enrichDetectedAgents($agents);

                        $heartbeat = $client->heartbeat(
                            $config->server,
                            $config->token,
                            $version,
                            $agents,
                            $config->linkedProjectIds(),
                        );

                        $consecutiveHeartbeatErrors = 0;
                        $heartbeatInterval = $heartbeat->heartbeatInterval;
                        $nowAfterHeartbeat = $clock->now();
                        $nextHeartbeatAt = $nowAfterHeartbeat->addSeconds($heartbeatInterval);
                        $nextJobsPollAt = $nowAfterHeartbeat->addSeconds($jobsPollInterval);

                        $this->dispatchPendingJobs(
                            jobs: $heartbeat->jobs,
                            client: $client,
                            agentRunStarter: $agentRunStarter,
                            askAgentStarter: $askAgentStarter,
                            runBriefDraftStarter: $runBriefDraftStarter,
                            jobRunner: $jobRunner,
                            config: $config,
                            version: $version,
                            clock: $clock,
                            activeRun: $activeRun,
                            activeAsk: $activeAsk,
                            activeBriefDraft: $activeBriefDraft,
                            warmAskSession: $warmAskSession,
                            nextRunPollAt: $nextRunPollAt,
                            nextAskPollAt: $nextAskPollAt,
                            nextAskChunkFlushAt: $nextAskChunkFlushAt,
                        );
                    } catch (UnauthorizedDeviceException $exception) {
                        $activeRun?->cancelGracefully();
                        $activeAsk?->cancelGracefully();
                        $activeBriefDraft?->cancel();
                        $this->error($exception->getMessage());

                        return self::FAILURE;
                    } catch (ServerRequestException $exception) {
                        $consecutiveHeartbeatErrors++;
                        $backoffSeconds = $this->backoffSeconds($consecutiveHeartbeatErrors);
                        $nextHeartbeatAt = $clock->now()->addSeconds($backoffSeconds);

                        if ($nextJobsPollAt->lt($nextHeartbeatAt)) {
                            $nextJobsPollAt = $nextHeartbeatAt;
                        }

                        $this->warn("Connection issue ({$exception->getMessage()}). Retrying in {$backoffSeconds}s...");
                    }
                }

                $now = $clock->now();
                $shouldExitWhenIdle = $this->shouldStop || ($maxCycles !== null && $heartbeatCycles >= $maxCycles);

                if ($activeRun === null && $activeAsk === null && $activeBriefDraft === null && ! $shouldExitWhenIdle && $now->gte($nextJobsPollAt)) {
                    try {
                        $poll = $client->listJobs($config->server, $config->token);
                        $consecutiveJobsPollErrors = 0;
                        $jobsPollInterval = $poll->pollInterval;
                        $nextJobsPollAt = $clock->now()->addSeconds($jobsPollInterval);

                        $this->dispatchPendingJobs(
                            jobs: $poll->jobs,
                            client: $client,
                            agentRunStarter: $agentRunStarter,
                            askAgentStarter: $askAgentStarter,
                            runBriefDraftStarter: $runBriefDraftStarter,
                            jobRunner: $jobRunner,
                            config: $config,
                            version: $version,
                            clock: $clock,
                            activeRun: $activeRun,
                            activeAsk: $activeAsk,
                            activeBriefDraft: $activeBriefDraft,
                            warmAskSession: $warmAskSession,
                            nextRunPollAt: $nextRunPollAt,
                            nextAskPollAt: $nextAskPollAt,
                            nextAskChunkFlushAt: $nextAskChunkFlushAt,
                        );
                    } catch (UnauthorizedDeviceException $exception) {
                        $this->error($exception->getMessage());

                        return self::FAILURE;
                    } catch (ServerRequestException $exception) {
                        $consecutiveJobsPollErrors++;
                        $backoffSeconds = $this->backoffSeconds($consecutiveJobsPollErrors);
                        $nextJobsPollAt = $clock->now()->addSeconds($backoffSeconds);
                        $this->warn("Job poll issue ({$exception->getMessage()}). Retrying in {$backoffSeconds}s...");
                    }
                }

                if ($activeRun === null && $activeAsk === null && $activeBriefDraft === null && ($this->shouldStop || ($maxCycles !== null && $heartbeatCycles >= $maxCycles))) {
                    break;
                }

                $runningJobMarker->sync($activeRun !== null || $activeAsk !== null || $activeBriefDraft !== null);

                if ($activeRun !== null || $activeAsk !== null || $activeBriefDraft !== null || $modelDiscovery->isProbing()) {
                    $sleeper->sleepMilliseconds(self::ACTIVE_PUMP_INTERVAL_MILLISECONDS, fn (): bool => $this->shouldStop);
                } else {
                    $sleepSeconds = $this->computeIdleSleepSeconds(
                        now: $clock->now(),
                        nextHeartbeatAt: $nextHeartbeatAt,
                        nextJobsPollAt: $nextJobsPollAt,
                        warmAskSession: $warmAskSession,
                    );
                    $sleeper->sleep($sleepSeconds, fn (): bool => $this->shouldStop);
                }
            }
        } finally {
            $modelDiscovery->stopProbe();

            if ($warmAskSession instanceof WarmAskSession) {
                $warmAskSession->close();
                $warmAskSession = null;
            }
        }

        $this->info('Keystone Companion stopped.');

        return self::SUCCESS;
    }

    /**
     * @param  list<CompanionJobData>  $jobs
     */
    private function dispatchPendingJobs(
        array $jobs,
        KeystoneClient $client,
        AgentRunStarter $agentRunStarter,
        AskAgentStarter $askAgentStarter,
        RunBriefDraftStarter $runBriefDraftStarter,
        JobRunner $jobRunner,
        CompanionConfigData $config,
        string $version,
        Clock $clock,
        ?ActiveAgentRun &$activeRun,
        ?ActiveAgentAsk &$activeAsk,
        ?ActiveRunBriefDraft &$activeBriefDraft,
        ?WarmAskSession &$warmAskSession,
        CarbonImmutable &$nextRunPollAt,
        CarbonImmutable &$nextAskPollAt,
        CarbonImmutable &$nextAskChunkFlushAt,
    ): void {
        foreach ($jobs as $pendingJob) {
            if ($this->shouldStop) {
                break;
            }

            if ($pendingJob->type === JobType::AgentRun->value) {
                if ($activeRun !== null) {
                    continue;
                }

                $activeRun = $this->startAgentRunJob($client, $agentRunStarter, $config, $pendingJob);
                if ($activeRun !== null) {
                    $nextRunPollAt = $clock->now();
                }

                continue;
            }

            if ($pendingJob->type === JobType::AskAgent->value) {
                if ($activeAsk !== null) {
                    continue;
                }

                $activeAsk = $this->startAskAgentJob($client, $askAgentStarter, $config, $pendingJob, $warmAskSession);
                if ($activeAsk !== null) {
                    $nextAskPollAt = $clock->now();
                    $nextAskChunkFlushAt = $clock->now();
                }

                continue;
            }

            if ($pendingJob->type === JobType::RunBriefDraft->value) {
                if ($activeBriefDraft !== null) {
                    continue;
                }

                $activeBriefDraft = $this->startRunBriefDraftJob($client, $runBriefDraftStarter, $config, $pendingJob);

                continue;
            }

            $this->handleSyncJob($client, $jobRunner, $config->server, $config->token, $pendingJob, $version);
        }
    }

    private function computeIdleSleepSeconds(
        CarbonImmutable $now,
        CarbonImmutable $nextHeartbeatAt,
        CarbonImmutable $nextJobsPollAt,
        ?WarmAskSession $warmAskSession,
    ): int {
        $nextWakeAt = $nextHeartbeatAt;

        if ($nextJobsPollAt->lt($nextWakeAt)) {
            $nextWakeAt = $nextJobsPollAt;
        }

        if ($warmAskSession instanceof WarmAskSession) {
            $warmExpiresAt = $warmAskSession->expiresAt(AskAgentStarter::WARM_IDLE_TIMEOUT_SECONDS);
            if ($warmExpiresAt->lt($nextWakeAt)) {
                $nextWakeAt = $warmExpiresAt;
            }
        }

        $diffMs = $now->diffInMilliseconds($nextWakeAt);

        return max(1, (int) ceil(max(0.0, $diffMs) / 1000.0));
    }

    private function tickActiveRun(
        ActiveAgentRun $activeRun,
        CompanionConfigData $config,
        CarbonImmutable $now,
        CarbonImmutable &$nextRunPollAt,
        Clock $clock,
    ): ?ActiveAgentRun {
        $activeRun->pump($config->server, $config->token);
        $nextRunPollAt = $this->clampPendingPermissionPollAt($nextRunPollAt, $clock, $activeRun->hasPendingPermissions());

        if ($now->gte($nextRunPollAt)) {
            $activeRun->flushEvents($config->server, $config->token);
            $activeRun->pollDecisionsAndTimeouts($config->server, $config->token);
            $activeRun->pollReplies($config->server, $config->token);
            $nextRunPollAt = $this->nextActivePollAt($clock, $activeRun->hasPendingPermissions());
        }

        if ($activeRun->isDroppedByServer()) {
            $this->warn("Agent run #{$activeRun->runId} was closed on Keystone.");

            return null;
        }

        if ($activeRun->isFinished()) {
            $summary = $activeRun->finishAndReport($config->server, $config->token);

            if ($summary['dropped'] || $activeRun->isDroppedByServer()) {
                $this->warn("Agent run #{$activeRun->runId} was closed on Keystone.");

                return null;
            }

            $this->reportRunOutcome($activeRun->runId, $summary);

            return null;
        }

        return $activeRun;
    }

    private function tickActiveAsk(
        ActiveAgentAsk $activeAsk,
        CompanionConfigData $config,
        CarbonImmutable $now,
        CarbonImmutable &$nextAskPollAt,
        CarbonImmutable &$nextAskChunkFlushAt,
        Clock $clock,
        ?WarmAskSession &$warmAskSession,
    ): ?ActiveAgentAsk {
        $activeAsk->pump($config->server, $config->token);
        $nextAskPollAt = $this->clampPendingPermissionPollAt($nextAskPollAt, $clock, $activeAsk->hasPendingPermissions());

        if ($activeAsk->hasQueuedChunks() && $now->gte($nextAskChunkFlushAt)) {
            $activeAsk->flushChunks($config->server, $config->token);
            $nextAskChunkFlushAt = $clock->now()->addMilliseconds(self::ASK_CHUNK_FLUSH_INTERVAL_MILLISECONDS);
        }

        if ($now->gte($nextAskPollAt)) {
            $activeAsk->pollDecisionsAndTimeouts($config->server, $config->token);
            $nextAskPollAt = $this->nextActivePollAt($clock, $activeAsk->hasPendingPermissions());
        }

        if ($activeAsk->isFinished()) {
            $summary = $activeAsk->finishAndReport($config->server, $config->token);
            $this->reportAskOutcome($activeAsk->messageId, $summary);
            $warmAskSession = $activeAsk->takeWarmSession($clock->now());

            return null;
        }

        return $activeAsk;
    }

    private function clampPendingPermissionPollAt(
        CarbonImmutable $nextPollAt,
        Clock $clock,
        bool $hasPendingPermissions,
    ): CarbonImmutable {
        if (! $hasPendingPermissions) {
            return $nextPollAt;
        }

        $fastPollAt = $clock->now()->addMilliseconds(self::PERMISSION_DECISION_POLL_INTERVAL_MILLISECONDS);

        return $nextPollAt->gt($fastPollAt) ? $fastPollAt : $nextPollAt;
    }

    private function nextActivePollAt(Clock $clock, bool $hasPendingPermissions): CarbonImmutable
    {
        return $hasPendingPermissions
            ? $clock->now()->addMilliseconds(self::PERMISSION_DECISION_POLL_INTERVAL_MILLISECONDS)
            : $clock->now()->addSeconds(self::ACTIVE_POLL_INTERVAL_SECONDS);
    }

    private function startAgentRunJob(
        KeystoneClient $client,
        AgentRunStarter $starter,
        CompanionConfigData $config,
        CompanionJobData $pendingJob,
    ): ?ActiveAgentRun {
        $claimedJob = $this->claimJobSafely($client, $config->server, $config->token, $pendingJob);

        if ($claimedJob === null) {
            return null;
        }

        $activeRun = $starter->start($config, $claimedJob);

        if ($activeRun === null) {
            $this->warn("Agent run job #{$claimedJob->id} failed before launch.");

            return null;
        }

        $this->line("Started agent run #{$activeRun->runId} on branch {$activeRun->branchName} ({$activeRun->worktreeDir}).");

        return $activeRun;
    }

    private function startRunBriefDraftJob(
        KeystoneClient $client,
        RunBriefDraftStarter $starter,
        CompanionConfigData $config,
        CompanionJobData $pendingJob,
    ): ?ActiveRunBriefDraft {
        $claimedJob = $this->claimJobSafely($client, $config->server, $config->token, $pendingJob);

        if ($claimedJob === null) {
            return null;
        }

        $draft = $starter->start($config, $claimedJob);

        if ($draft === null) {
            $this->warn("Run brief draft job #{$claimedJob->id} failed before launch.");

            return null;
        }

        $this->line("Started run brief draft #{$draft->runBriefId}.");

        return $draft;
    }

    private function tickActiveBriefDraft(
        ActiveRunBriefDraft $draft,
        KeystoneClient $client,
        CompanionConfigData $config,
    ): ?ActiveRunBriefDraft {
        $draft->pump();

        if (! $draft->isFinished()) {
            return $draft;
        }

        $reportedStatus = $draft->finishAndReport($client, $config->server, $config->token);
        $this->reportBriefDraftOutcome($draft, $reportedStatus);

        return null;
    }

    private function reportBriefDraftOutcome(ActiveRunBriefDraft $draft, string $reportedStatus): void
    {
        if ($reportedStatus === ActiveRunBriefDraft::CLOSED_BY_SERVER) {
            $this->warn("Run brief #{$draft->runBriefId} was closed on Keystone; dropping the draft.");

            return;
        }

        if ($reportedStatus === ActiveRunBriefDraft::REJECTED_BY_SERVER) {
            $this->warn("Keystone rejected the draft for run brief #{$draft->runBriefId}.");

            return;
        }

        if ($reportedStatus !== $draft->expectedStatusAfterFinish()) {
            $this->line("Run brief #{$draft->runBriefId} was already {$reportedStatus}; nothing changed.");

            return;
        }

        $this->line("Reported run brief draft #{$draft->runBriefId}.");
    }

    private function startAskAgentJob(
        KeystoneClient $client,
        AskAgentStarter $starter,
        CompanionConfigData $config,
        CompanionJobData $pendingJob,
        ?WarmAskSession &$warmAskSession,
    ): ?ActiveAgentAsk {
        $claimedJob = $this->claimJobSafely($client, $config->server, $config->token, $pendingJob);

        if ($claimedJob === null) {
            return null;
        }

        $activeAsk = $starter->start($config, $claimedJob, $warmAskSession);

        if ($activeAsk === null) {
            $this->warn("Ask job #{$claimedJob->id} failed before launch.");

            return null;
        }

        $this->line("Started ask #{$activeAsk->messageId} in {$activeAsk->repoPath}.");

        return $activeAsk;
    }

    private function handleSyncJob(
        KeystoneClient $client,
        JobRunner $jobRunner,
        string $serverUrl,
        string $token,
        CompanionJobData $pendingJob,
        string $version,
    ): void {
        $claimedJob = $this->claimJobSafely($client, $serverUrl, $token, $pendingJob);

        if ($claimedJob === null) {
            return;
        }

        try {
            $completed = $jobRunner->execute($serverUrl, $token, $claimedJob, $version);

            if ($completed) {
                $this->line("Completed {$claimedJob->type} job #{$claimedJob->id}.");
            } else {
                $this->warn("Rejected unsupported job type [{$claimedJob->type}] for job #{$claimedJob->id}.");
            }
        } catch (ServerRequestException $exception) {
            $this->warn("Failed to report result for job #{$claimedJob->id}: {$exception->getMessage()}");
        }
    }

    private function claimJobSafely(
        KeystoneClient $client,
        string $serverUrl,
        string $token,
        CompanionJobData $pendingJob,
    ): ?CompanionJobData {
        try {
            return $client->claimJob($serverUrl, $token, $pendingJob->id);
        } catch (JobConflictException|JobNotFoundException) {
            return null;
        } catch (ServerRequestException $exception) {
            $this->warn("Failed to claim job #{$pendingJob->id}: {$exception->getMessage()}");

            return null;
        }
    }

    /**
     * @param  array{status: string, dropped?: bool, branch: string, worktree: string, failure_reason: ?string}  $summary
     */
    private function reportRunOutcome(int $runId, array $summary): void
    {
        if ($summary['status'] === 'completed') {
            $this->info("Agent run #{$runId} completed.");
        } elseif ($summary['status'] === 'cancelled') {
            $this->warn("Agent run #{$runId} cancelled.");
        } else {
            $this->error("Agent run #{$runId} failed: ".($summary['failure_reason'] ?? 'unknown error'));
        }

        $this->line("  Branch:   {$summary['branch']}");
        $this->line("  Worktree: {$summary['worktree']}");
    }

    /**
     * @param  array{status: string, failure_reason: ?string, files_read: list<string>}  $summary
     */
    private function reportAskOutcome(int $messageId, array $summary): void
    {
        if ($summary['status'] === 'completed') {
            $fileCount = count($summary['files_read']);
            $label = $fileCount === 1 ? 'file' : 'files';
            $this->info("Ask #{$messageId} completed (read {$fileCount} {$label}).");

            return;
        }

        if ($summary['status'] === 'cancelled') {
            $this->warn("Ask #{$messageId} cancelled.");

            return;
        }

        $this->error("Ask #{$messageId} failed: ".($summary['failure_reason'] ?? 'unknown error'));
    }

    private function backoffSeconds(int $consecutiveErrors): int
    {
        $exponent = max(0, min($consecutiveErrors - 1, 6));

        return min(self::MAX_BACKOFF_SECONDS, self::BASE_BACKOFF_SECONDS * (2 ** $exponent));
    }

    private function registerSignalHandlers(): void
    {
        if (! function_exists('pcntl_signal')) {
            return;
        }

        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
        }

        $handler = function (): void {
            $this->shouldStop = true;
        };

        if (defined('SIGINT')) {
            pcntl_signal(SIGINT, $handler);
        }

        if (defined('SIGTERM')) {
            pcntl_signal(SIGTERM, $handler);
        }
    }
}
