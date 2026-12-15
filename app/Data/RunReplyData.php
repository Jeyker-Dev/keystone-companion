<?php

namespace App\Data;

readonly class RunReplyData
{
    public function __construct(
        public int $id,
        public string $body,
        public ?string $createdAt,
        public ?string $modeId = null,
    ) {}
}
