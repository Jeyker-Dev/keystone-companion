<?php

namespace App\Commands;

use App\Contracts\ReleaseSource;
use App\Contracts\ServiceManager;
use App\Exceptions\CompanionException;
use App\Exceptions\ServerRequestException;
use App\Exceptions\UnauthorizedDeviceException;
use App\Services\AgentDetector;
use App\Services\CompanionVersion;
use App\Services\ConfigStore;
use App\Services\KeystoneClient;
use LaravelZero\Framework\Commands\Command;

class StatusCommand extends Command
{
    protected $signature = 'status';

    protected $description = 'Show pairing status, server connection, background service, and detected agent CLIs';

    public function handle(
        ConfigStore $configStore,
        KeystoneClient $client,
        AgentDetector $agentDetector,
        ServiceManager $serviceManager,
        ReleaseSource $releaseSource,
    ): int {
        $config = $configStore->load();
        $serverUrl = $config?->server ?? $configStore->resolveServerUrl();

        $this->line("Server: {$serverUrl}");
        $this->line('Paired: '.($config !== null ? 'Yes' : 'No'));
        $this->line("Config: {$configStore->path()}");
        $this->line('Service: '.$this->formatServiceStatus($serviceManager));
        $this->line($this->formatUpdateStatus($releaseSource));

        if ($config !== null) {
            try {
                $identity = $client->me($config->server, $config->token);
                $this->line("Device: {$identity->deviceName}");
                $this->line("User:   {$identity->userDisplayName}");
            } catch (UnauthorizedDeviceException $exception) {
                $this->warn($exception->getMessage());
            } catch (ServerRequestException $exception) {
                $this->warn("Connection: Unreachable ({$exception->getMessage()})");
            }
        }

        $agents = $agentDetector->detect();

        if ($agents === []) {
            $this->line('Agents: None detected');
        } else {
            $formatted = array_map(
                static fn ($agent): string => "{$agent->cli->label()} ({$agent->version})",
                $agents,
            );
            $this->line('Agents: '.implode(', ', $formatted));
        }

        $links = $config?->links ?? [];

        if ($links === []) {
            $this->line('Links:  None');
        } else {
            $this->line('Links:');
            foreach ($links as $projectId => $path) {
                $this->line("  #{$projectId} -> {$path}");
            }
        }

        return self::SUCCESS;
    }

    private function formatUpdateStatus(ReleaseSource $releaseSource): string
    {
        $installedVersion = CompanionVersion::current();

        try {
            $latestVersion = $releaseSource->latest()->version;
        } catch (CompanionException) {
            return 'Update: could not check for new releases';
        }

        if (! version_compare($latestVersion, $installedVersion, '>')) {
            return "Update: up to date (v{$installedVersion})";
        }

        return "Update: v{$latestVersion} is available (installed v{$installedVersion}). Run `keystone-companion update`.";
    }

    private function formatServiceStatus(ServiceManager $serviceManager): string
    {
        $status = $serviceManager->status();

        return match (true) {
            ! $status->supported => 'Unsupported',
            ! $status->installed => 'Not installed',
            $status->running => 'Installed (running)',
            default => 'Installed (not running)',
        };
    }
}
