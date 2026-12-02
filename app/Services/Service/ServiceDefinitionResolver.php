<?php

namespace App\Services\Service;

use App\Data\CompanionConfigData;
use App\Data\ServiceDefinitionData;
use Phar;

class ServiceDefinitionResolver
{
    private const string DEFAULT_PATH = '/usr/local/bin:/usr/bin:/bin';

    public function resolve(
        ?string $pharPath = null,
        ?string $entryScriptPath = null,
        ?string $phpBinary = null,
    ): ServiceDefinitionData {
        $resolvedPhp = $phpBinary ?? PHP_BINARY;

        $activePhar = $pharPath ?? Phar::running(false);
        $rawScript = trim($activePhar) !== ''
            ? $activePhar
            : ($entryScriptPath ?? base_path('keystone-companion'));

        $resolvedScript = realpath($rawScript) ?: $rawScript;

        $envPath = getenv('PATH');
        $pathEnv = is_string($envPath) && trim($envPath) !== ''
            ? trim($envPath)
            : self::DEFAULT_PATH;

        $rawConfigDir = getenv(CompanionConfigData::CONFIG_DIR_ENV_KEY);
        $configDirEnv = is_string($rawConfigDir) && trim($rawConfigDir) !== ''
            ? trim($rawConfigDir)
            : null;

        return new ServiceDefinitionData(
            phpBinary: $resolvedPhp,
            scriptPath: $resolvedScript,
            pathEnv: $pathEnv,
            configDirEnv: $configDirEnv,
        );
    }
}
