<?php

namespace App\Services\Service;

use App\Exceptions\ServiceFileException;

class PosixServiceFiles
{
    public static function homeDir(?string $override = null): string
    {
        if (is_string($override) && trim($override) !== '') {
            return rtrim(trim($override), '\\/');
        }

        $home = getenv('HOME');

        if (is_string($home) && trim($home) !== '') {
            return rtrim(trim($home), '\\/');
        }

        return rtrim(sys_get_temp_dir(), '\\/');
    }

    public static function ensureDirectory(string $directory): void
    {
        if (is_dir($directory)) {
            return;
        }

        if (! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw ServiceFileException::directoryCreationFailed($directory);
        }
    }

    public static function readExisting(string $path): ?string
    {
        if (! is_file($path)) {
            return null;
        }

        $contents = @file_get_contents($path);

        return is_string($contents) ? $contents : null;
    }

    public static function write(string $path, string $contents): void
    {
        self::ensureDirectory(dirname($path));

        if (@file_put_contents($path, $contents) === false) {
            throw ServiceFileException::writeFailed($path);
        }
    }

    public static function restoreOrRemove(string $path, ?string $previousContents): void
    {
        if ($previousContents !== null) {
            @file_put_contents($path, $previousContents);

            return;
        }

        @unlink($path);
    }

    public static function remove(string $path): void
    {
        if (! is_file($path)) {
            return;
        }

        if (! @unlink($path) && is_file($path)) {
            throw ServiceFileException::deleteFailed($path);
        }
    }
}
