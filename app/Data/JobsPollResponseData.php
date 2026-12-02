<?php

namespace App\Data;

readonly class JobsPollResponseData
{
    /**
     * @param  list<CompanionJobData>  $jobs
     */
    public function __construct(
        public int $pollInterval,
        public array $jobs,
    ) {}
}
