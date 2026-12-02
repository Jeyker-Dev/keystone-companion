<?php

namespace App\Data;

readonly class AppendAskChunksResultData
{
    public function __construct(
        public int $appended,
        public int $lastSequence,
        public string $messageStatus,
        public bool $cancelRequested,
    ) {}
}
