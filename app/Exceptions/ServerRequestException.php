<?php

namespace App\Exceptions;

final class ServerRequestException extends CompanionException
{
    private bool $transient = false;

    private ?int $statusCode = null;

    public function isTransient(): bool
    {
        return $this->transient;
    }

    public function statusCode(): ?int
    {
        return $this->statusCode;
    }

    public static function fromStatus(int $status, string $context): self
    {
        $exception = new self("Keystone server returned HTTP {$status} while {$context}.");
        $exception->transient = $status >= 500 || $status === 429;
        $exception->statusCode = $status;

        return $exception;
    }

    public static function fromTransport(string $context, string $reason): self
    {
        $exception = new self("Unable to reach Keystone while {$context}: {$reason}");
        $exception->transient = true;

        return $exception;
    }

    public static function invalidPayload(string $context): self
    {
        return new self("Keystone returned an unexpected response while {$context}.");
    }
}
