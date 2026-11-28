<?php

namespace App\Exceptions;

final class ServerRequestException extends CompanionException
{
    public static function fromStatus(int $status, string $context): self
    {
        return new self("Keystone server returned HTTP {$status} while {$context}.");
    }

    public static function fromTransport(string $context, string $reason): self
    {
        return new self("Unable to reach Keystone while {$context}: {$reason}");
    }

    public static function invalidPayload(string $context): self
    {
        return new self("Keystone returned an unexpected response while {$context}.");
    }
}
