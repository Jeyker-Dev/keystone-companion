<?php

namespace App\Data;

readonly class ServiceStatusData
{
    public function __construct(
        public bool $supported,
        public bool $installed,
        public bool $running,
        public string $path,
        public ?string $state = null,
        public ?string $error = null,
    ) {}
}
