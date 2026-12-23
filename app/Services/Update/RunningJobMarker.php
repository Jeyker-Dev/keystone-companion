<?php

namespace App\Services\Update;

use App\Services\ConfigStore;

class RunningJobMarker
{
    private const string FILENAME = 'active-job.json';

    private const int EPERM = 1;

    private const int DIRECTORY_PERMISSIONS = 0700;

    public function __construct(private readonly ConfigStore $configStore) {}

    public function sync(bool $busy): void
    {
        if ($busy) {
            if ($this->recordedPid() === getmypid()) {
                return;
            }

            $this->ensureDirectory();
            file_put_contents($this->path(), json_encode(['pid' => getmypid()], JSON_THROW_ON_ERROR), LOCK_EX);

            return;
        }

        if ($this->recordedPid() === getmypid()) {
            @unlink($this->path());
        }
    }

    public function isBusy(): bool
    {
        $pid = $this->recordedPid();

        if ($pid === null) {
            return false;
        }

        if (! function_exists('posix_kill')) {
            return true;
        }

        return posix_kill($pid, 0) || posix_get_last_error() === self::EPERM;
    }

    private function recordedPid(): ?int
    {
        if (! is_file($this->path())) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($this->path()), true);
        $pid = is_array($decoded) ? ($decoded['pid'] ?? null) : null;

        return is_int($pid) ? $pid : null;
    }

    private function path(): string
    {
        return $this->configStore->dataDirectory().DIRECTORY_SEPARATOR.self::FILENAME;
    }

    private function ensureDirectory(): void
    {
        if (! is_dir($this->configStore->dataDirectory())) {
            mkdir($this->configStore->dataDirectory(), self::DIRECTORY_PERMISSIONS, true);
        }
    }
}
