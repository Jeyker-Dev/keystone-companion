<?php

namespace App\Exceptions;

final class UpdateChecksumMismatchException extends CompanionException
{
    public static function make(string $expected, string $actual): self
    {
        return new self("Checksum mismatch: expected {$expected}, got {$actual}. Nothing was replaced.");
    }
}
