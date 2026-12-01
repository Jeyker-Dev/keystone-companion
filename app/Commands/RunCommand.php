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
use App\Services\ActiveAgentRun;
use App\Services\AgentDetector;
use App\Services\AgentRunStarter;
use App\Services\CompanionVersion;
use App\Services\ConfigStore;
use App\Services\JobRunner;
use App\Services\KeystoneClient;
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
        $nextHeartbeatAt = $clock->now();
        $nextActivePollAt = $clock->now();

        $this->info("Keystone Companion v{$version} connected to {$config->server}. Press Ctrl+C to stop.");

        while (true) {
            $now = $clock->now();

            if ($this->shouldStop) {
                if ($activeRun instanceof ActiveAgentRun) {
                    $activeRun->cancelGracefully();
                } else {
                    break;
                }
            }

            if ($activeRun instanceof ActiveAgentRun) {
                try {
                    $activeRun->pump($config->server, $config->token);

                    if ($now->gte($nextActivePollAt)) {
                        $activeRun->flushEvents($config->server, $config->token);
                        $activeRun->pollDecisionsAndTimeouts($config->server, $config->token);
                        $nextActivePollAt = $clock->now()->addSeconds(self::ACTIVE_POLL_INTERVAL_SECONDS);
                    }

                    if ($activeRun->isFinished()) {
                        $summary = $activeRun->finishAndReport($config->server, $config->token);
                        $this->reportRunOutcome($activeRun->runId, $summary);
                        $activeRun = null;

                        if ($this->shouldStop) {
                            break;
                        }
                    }
                } catch (UnauthorizedDeviceException $exception) {
                    $activeRun->cancelGracefully();
                    $this->error($exception->getMessage());

                    return self::FAILURE;
                } catch (ServerRequestException $exception) {
                    $this->warn("Active run sync issue ({$exception->getMessage()}).");
                }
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
                                $nextActivePollAt = $clock->now();
                            }

                            continue;
                        }

                        $this->handleSyncJob($client, $jobRunner, $config->server, $config->token, $pendingJob, $version);
                    }
                } catch (UnauthorizedDeviceException $exception) {
                    $this->error($exception->getMessage());

                    return self::FAILURE;
                } catch (ServerRequestException $exception) {
                    $consecutiveErrors++;
                    $sleepSeconds = $this->backoffSeconds($consecutiveErrors);
                    $nextHeartbeatAt = $clock->now()->addSeconds($sleepSeconds);
                    $this->warn("Connection issue ({$exception->getMessage()}). Retrying in {$sleepSeconds}s...");
                }
            }

            if ($activeRun === null && ($this->shouldStop || ($maxCycles !== null && $heartbeatCycles >= $maxCycles))) {
                break;
            }

            if ($activeRun !== null) {
                $sleeper->sleepMilliseconds(self::ACTIVE_PUMP_INTERVAL_MILLISECONDS, fn (): bool => $this->shouldStop);
            } else {
                $sleeper->sleep($sleepSeconds, fn (): bool => $this->shouldStop);
            }
        }

        $this->info('Keystone Companion stopped.');

        return self::SUCCESS;
    }

    private function startAgentRunJob(
        KeystoneClient $client,
        AgentRunStarter $starter,
        CompanionConfigData $config,
        CompanionJobData $pendingJob,
    ): ?ActiveAgentRun {
        try {
            $claimedJob = $client->claimJob($config->server, $config->token, $pendingJob->id);
        } catch (JobConflictException|JobNotFoundException) {
            return null;
        } catch (ServerRequestException $exception) {
            $this->warn("Failed to claim job #{$pendingJob->id}: {$exception->getMessage()}");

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

    private function handleSyncJob(
        KeystoneClient $client,
        JobRunner $jobRunner,
        string $serverUrl,
        string $token,
        CompanionJobData $pendingJob,
        string $version,
    ): void {
        try {
            $claimedJob = $client->claimJob($serverUrl, $token, $pendingJob->id);
        } catch (JobConflictException|JobNotFoundException) {
            return;
        } catch (ServerRequestException $exception) {
            $this->warn("Failed to claim job #{$pendingJob->id}: {$exception->getMessage()}");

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
