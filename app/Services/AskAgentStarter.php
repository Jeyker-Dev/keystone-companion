<?php

namespace App\Services;

use App\Contracts\Clock;
use App\Data\CompanionAskDetailData;
use App\Data\CompanionConfigData;
use App\Data\CompanionJobData;
use App\Enums\AgentKind;
use App\Exceptions\JobNotFoundException;
use App\Exceptions\ServerRequestException;
use App\Services\Acp\AcpLauncher;
use App\Services\Acp\AcpSessionLifecycle;
use App\Services\Acp\AgentEventMapper;
use Carbon\CarbonImmutable;
use Throwable;

class AskAgentStarter
{
    public const int WARM_IDLE_TIMEOUT_SECONDS = 600;

    public function __construct(
        private readonly KeystoneClient $client,
        private readonly AcpLauncher $launcher,
        private readonly AgentEventMapper $eventMapper,
        private readonly AskPromptBuilder $promptBuilder,
        private readonly Clock $clock,
    ) {}

    public function start(
        CompanionConfigData $config,
        CompanionJobData $job,
        ?WarmAskSession &$warmSession = null,
    ): ?ActiveAgentAsk {
        $pickupAt = $this->clock->now();
        $messageId = $job->payload['ai_message_id'] ?? null;

        if (! is_numeric($messageId) || (int) $messageId <= 0) {
            $this->failJobBestEffort($config, $job->id, 'Missing ai_message_id in job payload.');

            return null;
        }

        $pickupMs = $this->calculatePickupMs($job->createdAt, $pickupAt);
        $requestedModelId = is_string($job->payload['model_id'] ?? null) && trim($job->payload['model_id']) !== ''
            ? trim($job->payload['model_id'])
            : null;
        $requestedEffortId = is_string($job->payload['effort_id'] ?? null) && trim($job->payload['effort_id']) !== ''
            ? trim($job->payload['effort_id'])
            : null;

        try {
            $ask = $this->client->getAsk($config->server, $config->token, (int) $messageId);
        } catch (JobNotFoundException|ServerRequestException $exception) {
            $this->failJobBestEffort($config, $job->id, $exception->getMessage());

            return null;
        }

        if ($ask->status !== 'pending') {
            return null;
        }

        $repoPath = $this->launcher->resolveLinkedRepo($config, $ask->projectId);
        if ($repoPath === null) {
            return $this->failPreLaunch(
                $config,
                $job->id,
                $ask->id,
                "Project #{$ask->projectId} is not linked to a valid git repository on this computer.",
                $pickupMs,
            );
        }

        $agentKind = AgentKind::tryFrom((string) ($job->payload['agent'] ?? AgentKind::Antigravity->value));
        if ($agentKind === null) {
            return $this->failPreLaunch(
                $config,
                $job->id,
                $ask->id,
                'This agent CLI is not supported by the companion.',
                $pickupMs,
            );
        }

        $binaryPath = $this->launcher->findAllowlistedBinary($agentKind);
        if ($binaryPath === null) {
            return $this->failPreLaunch(
                $config,
                $job->id,
                $ask->id,
                $agentKind->missingBinaryMessage(),
                $pickupMs,
            );
        }

        $normalizedRepo = realpath($repoPath) ?: $repoPath;
        $now = $this->clock->now();

        if ($warmSession !== null && $warmSession->matches(
            conversationId: $ask->conversationId,
            projectId: $ask->projectId,
            repoPath: $normalizedRepo,
            modeId: $agentKind->requiredModeId(),
            previousAssistantMessageId: $ask->previousAssistantMessageId,
            now: $now,
            idleTimeoutSeconds: self::WARM_IDLE_TIMEOUT_SECONDS,
        ) && $this->effortMatchesWarm($agentKind, $requestedEffortId, $warmSession)) {
            $reused = $warmSession;
            $warmSession = null;

            $warmActiveAsk = $this->tryStartWarm(
                $ask,
                $job->id,
                $repoPath,
                $reused,
                $agentKind,
                $requestedModelId,
                $requestedEffortId,
                $pickupMs,
            );
            if ($warmActiveAsk !== null) {
                return $warmActiveAsk;
            }
        }

        if ($warmSession !== null) {
            $warmSession->close();
            $warmSession = null;
        }

        $setupStartedAt = $this->clock->now();

        try {
            $started = $this->launcher->startAndInitialize($binaryPath, $repoPath, $agentKind->acpArguments());
        } catch (Throwable $exception) {
            return $this->failPreLaunch($config, $job->id, $ask->id, $exception->getMessage(), $pickupMs);
        }

        return new ActiveAgentAsk(
            messageId: $ask->id,
            jobId: $job->id,
            projectId: $ask->projectId,
            repoPath: $repoPath,
            prompt: $this->promptBuilder->build($ask),
            acp: $started['acp'],
            eventMapper: $this->eventMapper,
            client: $this->client,
            clock: $this->clock,
            initialRequestId: $started['initialRequestId'],
            requiredModeId: $agentKind->requiredModeId(),
            agentKind: $agentKind,
            requestedEffortId: $requestedEffortId,
            conversationId: $ask->conversationId,
            requestedModelId: $requestedModelId,
            pickupMs: $pickupMs,
            setupStartedAt: $setupStartedAt,
        );
    }

    private function effortMatchesWarm(AgentKind $agentKind, ?string $requestedEffortId, WarmAskSession $warmSession): bool
    {
        if (! $agentKind->supportsEffort() || $requestedEffortId === null) {
            return true;
        }

        return $requestedEffortId === $warmSession->currentEffortId;
    }

    private function tryStartWarm(
        CompanionAskDetailData $ask,
        int $jobId,
        string $repoPath,
        WarmAskSession $warmSession,
        AgentKind $agentKind,
        ?string $requestedModelId,
        ?string $requestedEffortId,
        ?int $pickupMs,
    ): ?ActiveAgentAsk {
        $setupStartedAt = $this->clock->now();
        $followUpPrompt = $this->promptBuilder->buildFollowUp($ask);
        $targetModelId = $this->resolveWarmTargetModel($warmSession, $requestedModelId);

        try {
            if ($targetModelId !== null) {
                $request = $agentKind->selectionRequest($warmSession->sessionId, 'model', $targetModelId);
                $initialRequestId = $warmSession->acp->sendRequest($request['method'], $request['params']);
                $initialPhase = AcpSessionLifecycle::PHASE_SETTING_MODEL;
            } else {
                $initialRequestId = $warmSession->acp->sendRequest('session/prompt', [
                    'sessionId' => $warmSession->sessionId,
                    'prompt' => [
                        ['type' => 'text', 'text' => $followUpPrompt],
                    ],
                ]);
                $initialPhase = AcpSessionLifecycle::PHASE_PROMPTING;
            }
        } catch (Throwable) {
            $warmSession->close();

            return null;
        }

        return new ActiveAgentAsk(
            messageId: $ask->id,
            jobId: $jobId,
            projectId: $ask->projectId,
            repoPath: $repoPath,
            prompt: $followUpPrompt,
            acp: $warmSession->acp,
            eventMapper: $this->eventMapper,
            client: $this->client,
            clock: $this->clock,
            initialRequestId: $initialRequestId,
            conversationId: $ask->conversationId,
            requestedModelId: $targetModelId,
            pickupMs: $pickupMs,
            setupStartedAt: $setupStartedAt,
            existingSessionId: $warmSession->sessionId,
            initialPhase: $initialPhase,
            initialModelId: $warmSession->currentModelId,
            defaultModelId: $warmSession->defaultModelId,
            agentKind: $agentKind,
            requestedEffortId: $requestedEffortId,
            initialEffortId: $warmSession->currentEffortId,
            requiredModeId: $warmSession->modeId,
        );
    }

    private function resolveWarmTargetModel(WarmAskSession $warmSession, ?string $requestedModelId): ?string
    {
        if ($requestedModelId !== null) {
            return $requestedModelId !== $warmSession->currentModelId ? $requestedModelId : null;
        }

        if ($warmSession->defaultModelId !== null && $warmSession->currentModelId !== $warmSession->defaultModelId) {
            return $warmSession->defaultModelId;
        }

        return null;
    }

    private function calculatePickupMs(?string $createdAtRaw, CarbonImmutable $pickupAt): ?int
    {
        if ($createdAtRaw === null || $createdAtRaw === '') {
            return null;
        }

        try {
            $createdAt = CarbonImmutable::parse($createdAtRaw);

            return (int) max(0, round($createdAt->diffInMilliseconds($pickupAt)));
        } catch (Throwable) {
            return null;
        }
    }

    private function failPreLaunch(
        CompanionConfigData $config,
        int $jobId,
        int $messageId,
        string $reason,
        ?int $pickupMs = null,
    ): null {
        $payload = [
            'status' => 'failed',
            'failure_reason' => $reason,
        ];

        if ($pickupMs !== null) {
            $payload['pickup_ms'] = $pickupMs;
        }

        try {
            $this->client->finishAsk($config->server, $config->token, $messageId, $payload);
        } catch (ServerRequestException) {
            $this->failJobBestEffort($config, $jobId, $reason);
        }

        return null;
    }

    private function failJobBestEffort(CompanionConfigData $config, int $jobId, string $reason): void
    {
        try {
            $this->client->failJob($config->server, $config->token, $jobId, $reason);
        } catch (ServerRequestException) {
            // Best-effort companion job sync.
        }
    }
}
