<?php

namespace App\Exceptions;

final class JobNotFoundException extends CompanionException
{
    public static function forJob(int $jobId): self
    {
        return new self("Job #{$jobId} was not found.");
    }
}
