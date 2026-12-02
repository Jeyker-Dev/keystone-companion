<?php

namespace App\Data;

readonly class CompanionJobData
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public int $id,
        public string $type,
        public array $payload,
        public ?string $createdAt = null,
    ) {}
}
