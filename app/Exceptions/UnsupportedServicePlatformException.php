<?php

namespace App\Exceptions;

final class UnsupportedServicePlatformException extends CompanionException
{
    public static function make(): self
    {
        return new self('Running as a service is supported on Linux (systemd) and macOS for now. Keep `keystone-companion run` open instead.');
    }
}
