<?php

namespace App\Services;

use App\Services\Acp\AcpClient;
use Carbon\CarbonImmutable;

class WarmAskSession
{
    public function __construct(
        public readonly int $conversationId,
        public readonly int $projectId,
        public readonly string $repoPath,
        public readonly string $modeId,
        public readonly AcpClient $acp,
        public readonly string $sessionId,
        public readonly ?string $defaultModelId,
        public readonly ?string $currentModelId,
        public readonly int $lastCompletedMessageId,
        public readonly CarbonImmutable $lastUsedAt,
        public readonly ?string $currentEffortId = null,
    ) {}

    public function isAlive(): bool
    {
        return $this->acp->isRunning();
    }

    public function expiresAt(int $idleTimeoutSeconds): CarbonImmutable
    {
        return $this->lastUsedAt->addSeconds($idleTimeoutSeconds);
    }

    public function isExpired(CarbonImmutable $now, int $idleTimeoutSeconds): bool
    {
        return $this->expiresAt($idleTimeoutSeconds)->lte($now);
    }

    public function matches(
        int $conversationId,
        int $projectId,
        string $repoPath,
        string $modeId,
        ?int $previousAssistantMessageId,
        CarbonImmutable $now,
        int $idleTimeoutSeconds,
    ): bool {
        if ($conversationId <= 0 || $previousAssistantMessageId === null) {
            return false;
        }

        if ($this->conversationId !== $conversationId
            || $this->projectId !== $projectId
            || $this->repoPath !== $repoPath
            || $this->modeId !== $modeId
            || $this->lastCompletedMessageId !== $previousAssistantMessageId
        ) {
            return false;
        }

        return ! $this->isExpired($now, $idleTimeoutSeconds) && $this->isAlive();
    }

    public function close(): void
    {
        $this->acp->stop();
    }
}
