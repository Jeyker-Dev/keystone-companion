<?php

namespace App\Services;

use App\Data\CompanionJobData;
use App\Enums\JobType;

class JobRunner
{
    public const string UNSUPPORTED_JOB_REASON = 'Unsupported job type';

    public const string UNSUPPORTED_JOB_ERROR_CODE = 'unknown_job_type';

    public function __construct(
        private readonly KeystoneClient $client,
    ) {}

    /**
     * Execute an already-claimed job using the fixed F1 allowlist (Ping only).
     */
    public function execute(
        string $serverUrl,
        string $token,
        CompanionJobData $job,
        string $companionVersion,
    ): bool {
        $knownType = JobType::tryFrom($job->type);

        if ($knownType === JobType::Ping) {
            $this->client->completeJob($serverUrl, $token, $job->id, [
                'pong' => true,
                'companion_version' => $companionVersion,
            ]);

            return true;
        }

        $this->client->failJob(
            $serverUrl,
            $token,
            $job->id,
            self::UNSUPPORTED_JOB_REASON,
            self::UNSUPPORTED_JOB_ERROR_CODE,
        );

        return false;
    }
}
