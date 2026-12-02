<?php

namespace App\Services\Service;

use App\Contracts\ProcessRunner;
use App\Contracts\ServiceManager;

class ServiceManagerFactory
{
    public static function forOsFamily(string $osFamily, ProcessRunner $processRunner): ServiceManager
    {
        return match ($osFamily) {
            'Linux' => new SystemdUserServiceManager($processRunner),
            'Darwin' => new LaunchdServiceManager($processRunner),
            default => new UnsupportedServiceManager,
        };
    }
}
