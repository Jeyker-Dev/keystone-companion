<?php

namespace App\Contracts;

use App\Data\ServiceDefinitionData;
use App\Data\ServiceStatusData;

interface ServiceManager
{
    public function isSupported(): bool;

    public function unitPath(): string;

    public function isInstalled(): bool;

    public function install(ServiceDefinitionData $definition): void;

    public function status(): ServiceStatusData;

    public function uninstall(): void;

    public function logsHint(): string;
}
