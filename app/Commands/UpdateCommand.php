<?php

namespace App\Commands;

use App\Contracts\InstalledBinary;
use App\Contracts\ReleaseSource;
use App\Contracts\ServiceManager;
use App\Exceptions\CompanionException;
use App\Services\CompanionVersion;
use App\Services\ConfigStore;
use App\Services\Service\ServiceDefinitionResolver;
use App\Services\Update\RunningJobMarker;
use App\Services\Update\SelfUpdater;
use LaravelZero\Framework\Commands\Command;

class UpdateCommand extends Command
{
    protected $signature = 'update';

    protected $description = 'Update the installed companion to the latest release and restart its service';

    public function handle(
        ReleaseSource $releaseSource,
        InstalledBinary $installedBinary,
        SelfUpdater $updater,
        RunningJobMarker $jobMarker,
        ConfigStore $configStore,
        ServiceManager $serviceManager,
        ServiceDefinitionResolver $definitionResolver,
    ): int {
        if ($jobMarker->isBusy()) {
            $this->error('A job is running on this computer. Update after it finishes.');

            return self::FAILURE;
        }

        $binaryPath = $installedBinary->path();

        if ($binaryPath === null) {
            $this->error('Update only works from the installed PHAR. Run the installed keystone-companion binary.');

            return self::FAILURE;
        }

        try {
            $release = $releaseSource->latest();
        } catch (CompanionException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $installedVersion = CompanionVersion::current();

        if (! version_compare($release->version, $installedVersion, '>')) {
            $this->info("Already up to date (v{$installedVersion}).");

            return self::SUCCESS;
        }

        try {
            $updater->update($release, $binaryPath);
        } catch (CompanionException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Updated to v{$release->version}.");

        return $this->restartService($configStore, $serviceManager, $definitionResolver);
    }

    private function restartService(
        ConfigStore $configStore,
        ServiceManager $serviceManager,
        ServiceDefinitionResolver $definitionResolver,
    ): int {
        if (! $serviceManager->isSupported() || $configStore->load() === null) {
            $this->line('Service not restarted: pair this computer, then run `keystone-companion service install`.');

            return self::SUCCESS;
        }

        try {
            $serviceManager->install($definitionResolver->resolve());
        } catch (CompanionException $exception) {
            $this->error("The binary was updated, but the service could not be restarted: {$exception->getMessage()}");

            return self::FAILURE;
        }

        $this->info('Service restarted.');

        return self::SUCCESS;
    }
}
