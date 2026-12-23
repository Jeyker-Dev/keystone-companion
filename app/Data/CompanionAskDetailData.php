<?php

namespace App\Data;

readonly class CompanionAskDetailData
{
    /**
     * @param  list<array{role: string, content: string}>  $history
     * @param  list<string>  $planSteps
     */
    public function __construct(
        public int $id,
        public int $conversationId,
        public int $projectId,
        public string $status,
        public string $projectContext,
        public array $history,
        public string $question,
        public ?int $previousAssistantMessageId = null,
        public ?int $taskId = null,
        public array $planSteps = [],
    ) {}
}
