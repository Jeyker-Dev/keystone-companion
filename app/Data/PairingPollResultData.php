<?php

namespace App\Data;

use App\Enums\PairingStatus;

readonly class PairingPollResultData
{
    public function __construct(
        public PairingStatus $status,
        public ?string $token = null,
        public ?string $deviceName = null,
    ) {}
}
