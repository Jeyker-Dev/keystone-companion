<?php

namespace App\Data;

readonly class RunPermissionDecisionData
{
    public function __construct(
        public int $id,
        public string $acpRequestId,
        public string $status,
        public ?string $chosenOptionId,
    ) {}
}
