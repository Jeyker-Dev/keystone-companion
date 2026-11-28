<?php

namespace App\Data;

readonly class HeartbeatResponseData
{
    /**
     * @param  list<CompanionJobData>  $jobs
     */
    public function __construct(
        public int $heartbeatInterval,
        public array $jobs,
    ) {}
}
