<?php

namespace App\Data;

readonly class DeviceIdentityData
{
    public function __construct(
        public int $deviceId,
        public string $deviceName,
        public string $platform,
        public string $version,
        public string $userDisplayName,
    ) {}
}
