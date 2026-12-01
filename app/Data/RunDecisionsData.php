<?php

namespace App\Data;

readonly class RunDecisionsData
{
    /**
     * @param  list<RunPermissionDecisionData>  $decisions
     */
    public function __construct(
        public bool $cancelRequested,
        public array $decisions,
    ) {}
}
