<?php

namespace App\Data;

use App\Enums\AgentCli;

readonly class DetectedAgentData
{
    public function __construct(
        public AgentCli $cli,
        public string $version,
    ) {}

    /**
     * @return array{name: string, version: string}
     */
    public function toPayload(): array
    {
        return [
            'name' => $this->cli->value,
            'version' => $this->version,
        ];
    }
}
