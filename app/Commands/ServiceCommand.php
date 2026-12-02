<?php

namespace App\Commands;

use App\Contracts\ServiceManager;
use App\Exceptions\CompanionException;
use App\Exceptions\UnsupportedServicePlatformException;
use App\Services\ConfigStore;
use App\Services\Service\ServiceDefinitionResolver;
use LaravelZero\Framework\Commands\Command;

class ServiceCommand extends Command
{
    protected $signature = 'service
        {action? : Service action to run (install, status, uninstall)}';

    protected $description = 'Manage Keystone Companion as a per-user background service';

    protected function configure(): void
    {
        $this->setHelp(<<<'HELP'
Manage Keystone Companion as a per-user background service (no root or sudo required).

Actions:
  install    Install and start the user service (systemd on Linux, launchd on macOS)
  status     Show whether the service is installed and currently running
  uninstall  Stop, disable, and remove the user service
HELP);
    }

    public function handle(
        ServiceManager $serviceManager,
        ConfigStore $configStore,
        ServiceDefinitionResolver $definitionResolver,
    ): int {
        $action = $this->argument('action');

        if (! is_string($action) || trim($action) === '') {
            $this->printUsage();

            return self::SUCCESS;
        }

        return match (strtolower(trim($action))) {
            'install' => $this->install($serviceManager, $configStore, $definitionResolver),
            'status' => $this->serviceStatus($serviceManager),
            'uninstall' => $this->uninstall($serviceManager),
            default => $this->unknownAction($action),
        };
    }

    private function install(
        ServiceManager $serviceManager,
        ConfigStore $configStore,
        ServiceDefinitionResolver $definitionResolver,
    ): int {
        if (! $serviceManager->isSupported()) {
            $this->error(UnsupportedServicePlatformException::make()->getMessage());

            return self::FAILURE;
        }

        if ($configStore->load() === null) {
            $this->error('This computer is not paired yet. Run `keystone-companion pair` first.');

            return self::FAILURE;
        }

        try {
            $serviceManager->install($definitionResolver->resolve());
        } catch (CompanionException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Service installed and started.');
        $this->line("  Unit: {$serviceManager->unitPath()}");
        $this->line("  Logs: {$serviceManager->logsHint()}");

        return self::SUCCESS;
    }

    private function serviceStatus(ServiceManager $serviceManager): int
    {
        if (! $serviceManager->isSupported()) {
            $this->error(UnsupportedServicePlatformException::make()->getMessage());

            return self::FAILURE;
        }

        $status = $serviceManager->status();

        $this->line('Installed: '.($status->installed ? 'Yes' : 'No'));
        $this->line('Running:   '.($status->running ? 'Yes' : 'No'));
        $this->line("Path:      {$status->path}");

        if ($status->error !== null) {
            $this->warn($status->error);
        }

        return $status->running ? self::SUCCESS : self::FAILURE;
    }

    private function uninstall(ServiceManager $serviceManager): int
    {
        if (! $serviceManager->isSupported()) {
            $this->error(UnsupportedServicePlatformException::make()->getMessage());

            return self::FAILURE;
        }

        if (! $serviceManager->isInstalled()) {
            $this->line('Service is not installed.');

            return self::SUCCESS;
        }

        try {
            $serviceManager->uninstall();
        } catch (CompanionException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Service uninstalled.');

        return self::SUCCESS;
    }

    private function printUsage(): void
    {
        $this->line($this->getDescription());
        $this->newLine();
        $this->line('Usage:');
        $this->line('  keystone-companion service <action>');
        $this->newLine();
        $this->line('Actions:');
        $this->line('  install    Install and start the user service (systemd on Linux, launchd on macOS)');
        $this->line('  status     Show whether the service is installed and currently running');
        $this->line('  uninstall  Stop, disable, and remove the user service');
    }

    private function unknownAction(string $action): int
    {
        $this->error("Unknown service action [{$action}]. Expected one of: install, status, uninstall.");

        return self::FAILURE;
    }
}
