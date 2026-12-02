<?php

namespace App\Exceptions;

final class ServiceManagerCommandException extends CompanionException
{
    public static function systemctl(string $subcommand, string $reason): self
    {
        return new self("Failed to run `systemctl --user {$subcommand}`: {$reason}. Ensure a user systemd session is running, or keep `keystone-companion run` open instead.");
    }

    public static function launchctl(string $subcommand, string $reason): self
    {
        return new self("Failed to run `launchctl {$subcommand}`: {$reason}.");
    }
}
