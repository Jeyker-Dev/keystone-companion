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
use App\Services\AgentDetector;
use App\Services\AgentRunStarter;
use App\Services\AskAgentStarter;
use App\Services\CompanionVersion;
use App\Services\ConfigStore;
use App\Services\JobRunner;
use App\Services\KeystoneClient;
use Carbon\CarbonImmutable;
use LaravelZero\Framework\Commands\Command;

class RunCommand extends Command
{
    public const int ACTIVE_POLL_INTERVAL_SECONDS = 2;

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
        JobRunner $jobRunner,
        AgentRunStarter $agentRunStarter,
        AskAgentStarter $askAgentStarter,
        Sleeper $sleeper,
        Clock $clock,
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
        $consecutiveErrors = 0;
        $heartbeatCycles = 0;

        $activeRun = null;
        $activeAsk = null;
        $nextHeartbeatAt = $clock->now();
        $nextRunPollAt = $clock->now();
        $nextAskPollAt = $clock->now();

        $this->info("Keystone Companion v{$version} connected to {$config->server}. Press Ctrl+C to stop.");

        while (true) {
            $now = $clock->now();

            if ($this->shouldStop) {
                if ($activeRun instanceof ActiveAgentRun) {
                    $activeRun->cancelGracefully();
                }

                if ($activeAsk instanceof ActiveAgentAsk) {
                    $activeAsk->cancelGracefully();
                }

                if ($activeRun === null && $activeAsk === null) {
                    break;
                }
            }

            if ($activeRun instanceof ActiveAgentRun) {
                try {
                    $activeRun = $this->tickActiveRun($activeRun, $config, $now, $nextRunPollAt, $clock);
                } catch (UnauthorizedDeviceException $exception) {
                    $activeRun->cancelGracefully();
                    $activeAsk?->cancelGracefully();
                    $this->error($exception->getMessage());

                    return self::FAILURE;
                } catch (ServerRequestException $exception) {
                    $this->warn("Active run sync issue ({$exception->getMessage()}).");
                }
            }

            if ($activeAsk instanceof ActiveAgentAsk) {
                try {
                    $activeAsk = $this->tickActiveAsk($activeAsk, $config, $now, $nextAskPollAt, $clock);
                } catch (UnauthorizedDeviceException $exception) {
                    $activeRun?->cancelGracefully();
                    $activeAsk->cancelGracefully();
                    $this->error($exception->getMessage());

                    return self::FAILURE;
                } catch (ServerRequestException $exception) {
                    $this->warn("Active ask sync issue ({$exception->getMessage()}).");
                }
            }

            if ($this->shouldStop && $activeRun === null && $activeAsk === null) {
                break;
            }

            $now = $clock->now();
            $sleepSeconds = $heartbeatInterval;

            if ($now->gte($nextHeartbeatAt)) {
                $heartbeatCycles++;
                $config = $configStore->load() ?? $config;

                try {
                    $agents = $agentDetector->detect();
                    $heartbeat = $client->heartbeat(
                        $config->server,
                        $config->token,
                        $version,
                        $agents,
                        $config->linkedProjectIds(),
                    );

                    $consecutiveErrors = 0;
                    $heartbeatInterval = $heartbeat->heartbeatInterval;
                    $sleepSeconds = $heartbeatInterval;
                    $nextHeartbeatAt = $clock->now()->addSeconds($heartbeatInterval);

                    foreach ($heartbeat->jobs as $pendingJob) {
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

                            $activeAsk = $this->startAskAgentJob($client, $askAgentStarter, $config, $pendingJob);
                            if ($activeAsk !== null) {
                                $nextAskPollAt = $clock->now();
                            }

                            continue;
                        }

                        $this->handleSyncJob($client, $jobRunner, $config->server, $config->token, $pendingJob, $version);
                    }
                } catch (UnauthorizedDeviceException $exception) {
                    $activeRun?->cancelGracefully();
                    $activeAsk?->cancelGracefully();
                    $this->error($exception->getMessage());

                    return self::FAILURE;
                } catch (ServerRequestException $exception) {
                    $consecutiveErrors++;
                    $sleepSeconds = $this->backoffSeconds($consecutiveErrors);
                    $nextHeartbeatAt = $clock->now()->addSeconds($sleepSeconds);
                    $this->warn("Connection issue ({$exception->getMessage()}). Retrying in {$sleepSeconds}s...");
                }
            }

            if ($activeRun === null && $activeAsk === null && ($this->shouldStop || ($maxCycles !== null && $heartbeatCycles >= $maxCycles))) {
                break;
            }

            if ($activeRun !== null || $activeAsk !== null) {
                $sleeper->sleepMilliseconds(self::ACTIVE_PUMP_INTERVAL_MILLISECONDS, fn (): bool => $this->shouldStop);
            } else {
                $sleeper->sleep($sleepSeconds, fn (): bool => $this->shouldStop);
            }
        }

        $this->info('Keystone Companion stopped.');

        return self::SUCCESS;
    }

    private function tickActiveRun(
        ActiveAgentRun $activeRun,
        CompanionConfigData $config,
        CarbonImmutable $now,
        CarbonImmutable &$nextRunPollAt,
        Clock $clock,
    ): ?ActiveAgentRun {
        $activeRun->pump($config->server, $config->token);

        if ($now->gte($nextRunPollAt)) {
            $activeRun->flushEvents($config->server, $config->token);
            $activeRun->pollDecisionsAndTimeouts($config->server, $config->token);
            $nextRunPollAt = $clock->now()->addSeconds(self::ACTIVE_POLL_INTERVAL_SECONDS);
        }

        if ($activeRun->isFinished()) {
            $summary = $activeRun->finishAndReport($config->server, $config->token);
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
        Clock $clock,
    ): ?ActiveAgentAsk {
        $activeAsk->pump();

        if ($now->gte($nextAskPollAt)) {
            $activeAsk->flushChunks($config->server, $config->token);
            $nextAskPollAt = $clock->now()->addSeconds(self::ACTIVE_POLL_INTERVAL_SECONDS);
        }

        if ($activeAsk->isFinished()) {
            $summary = $activeAsk->finishAndReport($config->server, $config->token);
            $this->reportAskOutcome($activeAsk->messageId, $summary);

            return null;
        }

        return $activeAsk;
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

    private function startAskAgentJob(
        KeystoneClient $client,
        AskAgentStarter $starter,
        CompanionConfigData $config,
        CompanionJobData $pendingJob,
    ): ?ActiveAgentAsk {
        $claimedJob = $this->claimJobSafely($client, $config->server, $config->token, $pendingJob);

        if ($claimedJob === null) {
            return null;
        }

        $activeAsk = $starter->start($config, $claimedJob);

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
     * @param  array{status: string, branch: string, worktree: string, failure_reason: ?string}  $summary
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
