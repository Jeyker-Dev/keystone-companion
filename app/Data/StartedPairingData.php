<?php

namespace App\Data;

readonly class StartedPairingData
{
    public function __construct(
        public string $userCode,
        public string $deviceCode,
        public string $verificationUrl,
        public int $expiresIn,
        public int $interval,
    ) {}

    public function formattedUserCode(): string
    {
        $normalized = strtoupper(str_replace(['-', ' '], '', $this->userCode));

        if (strlen($normalized) <= 4) {
            return $normalized;
        }

        return substr($normalized, 0, 4).'-'.substr($normalized, 4);
    }

    public function verificationUrlWithCode(): string
    {
        $separator = str_contains($this->verificationUrl, '?') ? '&' : '?';

        return $this->verificationUrl.$separator.'code='.rawurlencode($this->formattedUserCode());
    }
}
