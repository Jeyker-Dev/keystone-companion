<?php

namespace App\Services\Acp;

readonly class AcpPumpResultData
{
    /**
     * @param  list<array<string, mixed>>  $responses
     * @param  list<array<string, mixed>>  $notifications
     * @param  list<array<string, mixed>>  $requests
     */
    public function __construct(
        public array $responses,
        public array $notifications,
        public array $requests,
        public bool $running,
        public ?int $exitCode,
        public string $stderrOutput = '',
    ) {}
}
