<?php

namespace App\Commands;

use App\Contracts\Sleeper;
use App\Data\CompanionJobData;
use App\Exceptions\JobConflictException;
use App\Exceptions\JobNotFoundException;
use App\Exceptions\ServerRequestException;
use App\Exceptions\UnauthorizedDeviceException;
use App\Services\AgentDetector;
use App\Services\CompanionVersion;
use App\Services\ConfigStore;
use App\Services\JobRunner;
use App\Services\KeystoneClient;
use LaravelZero\Framework\Commands\Command;

class RunCommand extends Command
{
    private const int BASE_BACKOFF_SECONDS = 5;

    private const int MAX_BACKOFF_SECONDS = 60;

    protected $signature = 'run
        {--max-cycles= : Stop after N heartbeat cycles}';

    protected $description = 'Run the companion heartbeat and job polling loop';

    private bool $shouldStop = false;

    public function handle(
        ConfigStore $configStore,
        KeystoneClient $client,
        AgentDetector $agentDetector,
        JobRunner $jobRunner,
        Sleeper $sleeper,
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
        $interval = KeystoneClient::DEFAULT_HEARTBEAT_INTERVAL_SECONDS;
        $consecutiveErrors = 0;
        $cycles = 0;

        $this->info("Keystone Companion v{$version} connected to {$config->server}. Press Ctrl+C to stop.");

        while (! $this->shouldStop) {
            $cycles++;
            $sleepSeconds = $interval;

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
                $interval = $heartbeat->heartbeatInterval;
                $sleepSeconds = $interval;

                foreach ($heartbeat->jobs as $pendingJob) {
                    if ($this->shouldStop) {
                        break;
                    }

                    $this->handlePendingJob($client, $jobRunner, $config->server, $config->token, $pendingJob, $version);
                }
            } catch (UnauthorizedDeviceException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            } catch (ServerRequestException $exception) {
                $consecutiveErrors++;
                $sleepSeconds = $this->backoffSeconds($consecutiveErrors);
                $this->warn("Connection issue ({$exception->getMessage()}). Retrying in {$sleepSeconds}s...");
            }

            if ($this->shouldStop || ($maxCycles !== null && $cycles >= $maxCycles)) {
                break;
            }

            $sleeper->sleep($sleepSeconds, fn (): bool => $this->shouldStop);
        }

        $this->info('Keystone Companion stopped.');

        return self::SUCCESS;
    }

    private function handlePendingJob(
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
