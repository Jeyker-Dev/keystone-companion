<?php

namespace App\Data;

readonly class ServiceDefinitionData
{
    public function __construct(
        public string $phpBinary,
        public string $scriptPath,
        public string $pathEnv,
        public ?string $configDirEnv = null,
    ) {}
}
