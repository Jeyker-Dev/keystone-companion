<?php

namespace App\Data;

readonly class ReleaseData
{
    public function __construct(
        public string $version,
        public string $pharUrl,
        public string $checksumUrl,
    ) {}
}
