<?php

namespace App\Data;

readonly class RunWaitingData
{
    public function __construct(
        public int $id,
        public string $status,
        public ?string $waitingSince,
    ) {}
}
