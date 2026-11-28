<?php

namespace App\Exceptions;

final class JobConflictException extends CompanionException
{
    public static function forJob(int $jobId): self
    {
        return new self("Job #{$jobId} was already claimed or expired.");
    }
}
