<?php

namespace App\Data;

readonly class AgentRunDetailData
{
    public function __construct(
        public int $id,
        public string $agent,
        public string $status,
        public int $projectId,
        public string $branchName,
        public string $prompt,
    ) {}
}
