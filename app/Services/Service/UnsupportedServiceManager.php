<?php

namespace App\Services\Service;

use App\Contracts\ServiceManager;
use App\Data\ServiceDefinitionData;
use App\Data\ServiceStatusData;
use App\Exceptions\UnsupportedServicePlatformException;

class UnsupportedServiceManager implements ServiceManager
{
    public function isSupported(): bool
    {
        return false;
    }

    public function unitPath(): string
    {
        return '';
    }

    public function isInstalled(): bool
    {
        return false;
    }

    public function install(ServiceDefinitionData $definition): void
    {
        throw UnsupportedServicePlatformException::make();
    }

    public function status(): ServiceStatusData
    {
        return new ServiceStatusData(
            supported: false,
            installed: false,
            running: false,
            path: '',
            error: UnsupportedServicePlatformException::make()->getMessage(),
        );
    }

    public function uninstall(): void
    {
        throw UnsupportedServicePlatformException::make();
    }

    public function logsHint(): string
    {
        return '';
    }
}
