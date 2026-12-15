<?php

namespace App\Services;

use App\Data\CompanionConfigData;
use App\Exceptions\CorruptedConfigException;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

class ConfigStore
{
    private const string APP_DIR_NAME = 'keystone-companion';

    private const int DIR_PERMISSIONS = 0700;

    private const int FILE_PERMISSIONS = 0600;

    public function __construct(
        private readonly ?string $directoryOverride = null,
        private readonly ?string $dataDirectoryOverride = null,
    ) {}

    public function directory(): string
    {
        if ($this->directoryOverride !== null && trim($this->directoryOverride) !== '') {
            return rtrim($this->directoryOverride, DIRECTORY_SEPARATOR);
        }

        $envDir = getenv(CompanionConfigData::CONFIG_DIR_ENV_KEY);
        if (is_string($envDir) && trim($envDir) !== '') {
            return rtrim(trim($envDir), DIRECTORY_SEPARATOR);
        }

        return match (PHP_OS_FAMILY) {
            'Windows' => $this->windowsConfigDir(),
            'Darwin' => $this->homeDir().'/Library/Application Support/'.self::APP_DIR_NAME,
            default => $this->linuxConfigDir(),
        };
    }

    public function dataDirectory(): string
    {
        if ($this->dataDirectoryOverride !== null && trim($this->dataDirectoryOverride) !== '') {
            return rtrim($this->dataDirectoryOverride, DIRECTORY_SEPARATOR);
        }

        $envDir = getenv(CompanionConfigData::DATA_DIR_ENV_KEY);
        if (is_string($envDir) && trim($envDir) !== '') {
            return rtrim(trim($envDir), DIRECTORY_SEPARATOR);
        }

        return match (PHP_OS_FAMILY) {
            'Windows' => $this->windowsDataDir(),
            'Darwin' => $this->homeDir().'/Library/Application Support/'.self::APP_DIR_NAME,
            default => $this->linuxDataDir(),
        };
    }

    public function path(): string
    {
        return $this->directory().DIRECTORY_SEPARATOR.CompanionConfigData::CONFIG_FILENAME;
    }

    public function resolveServerUrl(?string $optionServer = null): string
    {
        if (is_string($optionServer) && trim($optionServer) !== '') {
            return rtrim(trim($optionServer), '/');
        }

        $envServer = getenv(CompanionConfigData::SERVER_ENV_KEY);
        if (is_string($envServer) && trim($envServer) !== '') {
            return rtrim(trim($envServer), '/');
        }

        return CompanionConfigData::DEFAULT_SERVER_URL;
    }

    public function load(): ?CompanionConfigData
    {
        $path = $this->path();

        if (! is_file($path)) {
            return null;
        }

        $raw = @file_get_contents($path);
        if (! is_string($raw)) {
            throw CorruptedConfigException::forPath($path);
        }

        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw CorruptedConfigException::forPath($path);
        }

        if (! is_array($decoded)) {
            throw CorruptedConfigException::forPath($path);
        }

        $server = $decoded['server'] ?? null;
        $token = $decoded['token'] ?? null;

        if (! is_string($server) || trim($server) === '' || ! is_string($token) || trim($token) === '') {
            throw CorruptedConfigException::forPath($path);
        }

        $links = [];
        $rawLinks = $decoded['links'] ?? [];

        if (is_array($rawLinks)) {
            foreach ($rawLinks as $projectId => $repoPath) {
                if ((is_int($projectId) || ctype_digit((string) $projectId)) && (int) $projectId > 0 && is_string($repoPath) && trim($repoPath) !== '') {
                    $links[(int) $projectId] = trim($repoPath);
                }
            }
        }

        ksort($links);

        $setup = $this->parseSetup($decoded, $path);

        return new CompanionConfigData(
            server: rtrim(trim($server), '/'),
            token: trim($token),
            links: $links,
            setup: $setup,
        );
    }

    public function save(CompanionConfigData $config): void
    {
        $dir = $this->directory();

        if (! is_dir($dir) && ! mkdir($dir, self::DIR_PERMISSIONS, true) && ! is_dir($dir)) {
            throw new RuntimeException("Unable to create configuration directory [{$dir}].");
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            chmod($dir, self::DIR_PERMISSIONS);
        }

        $serializedLinks = [];

        foreach ($config->links as $projectId => $repoPath) {
            $serializedLinks[(string) $projectId] = $repoPath;
        }

        $serializedSetup = [];

        foreach ($config->setup as $projectId => $command) {
            $serializedSetup[(string) $projectId] = array_values($command);
        }

        $payload = [
            'server' => rtrim($config->server, '/'),
            'token' => $config->token,
        ];

        if ($serializedLinks !== []) {
            $payload['links'] = $serializedLinks;
        }

        if ($serializedSetup !== []) {
            $payload['setup'] = $serializedSetup;
        }

        $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;

        $tempPath = $dir.DIRECTORY_SEPARATOR.'.config.json.tmp.'.bin2hex(random_bytes(8));

        if (! touch($tempPath)) {
            throw new RuntimeException("Unable to create temporary configuration file in [{$dir}].");
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            chmod($tempPath, self::FILE_PERMISSIONS);
        }

        $written = file_put_contents($tempPath, $encoded, LOCK_EX);

        if ($written === false) {
            @unlink($tempPath);
            throw new RuntimeException("Unable to write configuration file in [{$dir}].");
        }

        $targetPath = $this->path();

        if (! rename($tempPath, $targetPath)) {
            @unlink($tempPath);
            throw new RuntimeException("Unable to persist configuration file [{$targetPath}].");
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            chmod($targetPath, self::FILE_PERMISSIONS);
        }
    }

    public function delete(): bool
    {
        $path = $this->path();

        if (! is_file($path)) {
            return false;
        }

        return @unlink($path);
    }

    /**
     * @param  array<mixed>  $decoded
     * @return array<int, list<string>>
     */
    private function parseSetup(array $decoded, string $path): array
    {
        if (! array_key_exists('setup', $decoded)) {
            return [];
        }

        $rawSetup = $decoded['setup'];

        if (! is_array($rawSetup)) {
            throw CorruptedConfigException::invalidSetup($path, 'The setup section must be an object keyed by project ID.');
        }

        $setup = [];

        foreach ($rawSetup as $projectId => $command) {
            if ((! is_int($projectId) && ! ctype_digit((string) $projectId)) || (int) $projectId <= 0) {
                throw CorruptedConfigException::invalidSetup($path, 'Setup project IDs must be positive integers.');
            }

            try {
                $setup[(int) $projectId] = SetupCommandValidator::validate($command);
            } catch (InvalidArgumentException $exception) {
                throw CorruptedConfigException::invalidSetup($path, $exception->getMessage());
            }
        }

        ksort($setup);

        return $setup;
    }

    private function linuxConfigDir(): string
    {
        $xdg = getenv('XDG_CONFIG_HOME');

        if (is_string($xdg) && trim($xdg) !== '') {
            return rtrim(trim($xdg), '/').'/'.self::APP_DIR_NAME;
        }

        return $this->homeDir().'/.config/'.self::APP_DIR_NAME;
    }

    private function linuxDataDir(): string
    {
        $xdg = getenv('XDG_DATA_HOME');

        if (is_string($xdg) && trim($xdg) !== '') {
            return rtrim(trim($xdg), '/').'/'.self::APP_DIR_NAME;
        }

        return $this->homeDir().'/.local/share/'.self::APP_DIR_NAME;
    }

    private function windowsConfigDir(): string
    {
        $appData = getenv('APPDATA');

        if (is_string($appData) && trim($appData) !== '') {
            return rtrim(trim($appData), '\\/').DIRECTORY_SEPARATOR.self::APP_DIR_NAME;
        }

        return $this->homeDir().DIRECTORY_SEPARATOR.'AppData'.DIRECTORY_SEPARATOR.'Roaming'.DIRECTORY_SEPARATOR.self::APP_DIR_NAME;
    }

    private function windowsDataDir(): string
    {
        $localAppData = getenv('LOCALAPPDATA');

        if (is_string($localAppData) && trim($localAppData) !== '') {
            return rtrim(trim($localAppData), '\\/').DIRECTORY_SEPARATOR.self::APP_DIR_NAME;
        }

        return $this->windowsConfigDir();
    }

    private function homeDir(): string
    {
        foreach (['HOME', 'USERPROFILE'] as $envKey) {
            $value = getenv($envKey);
            if (is_string($value) && trim($value) !== '') {
                return rtrim(trim($value), '\\/');
            }
        }

        return rtrim(sys_get_temp_dir(), '\\/');
    }
}
