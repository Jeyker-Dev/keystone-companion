<?php

namespace App\Exceptions;

final class CorruptedConfigException extends CompanionException
{
    public static function forPath(string $path): self
    {
        return new self("Configuration file [{$path}] is unreadable or corrupted.");
    }
}
