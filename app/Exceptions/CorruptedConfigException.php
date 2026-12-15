<?php

namespace App\Exceptions;

final class CorruptedConfigException extends CompanionException
{
    public static function forPath(string $path): self
    {
        return new self("Configuration file [{$path}] is unreadable or corrupted.");
    }

    public static function invalidSetup(string $path, string $reason): self
    {
        return new self("Configuration file [{$path}] has an invalid setup configuration: {$reason}");
    }
}
