<?php

namespace App\Services\Acp;

class AcpSessionLifecycle
{
    public const string PHASE_INITIALIZING = 'initializing';

    public const string PHASE_CREATING_SESSION = 'creating_session';

    public const string PHASE_SETTING_MODE = 'setting_mode';

    public const string PHASE_SETTING_MODEL = 'setting_model';

    public const string PHASE_PROMPTING = 'prompting';

    public const string PHASE_FINISHED = 'finished';

    private string $phase;

    private int $pendingRequestId;

    private ?string $sessionId;

    private ?string $defaultModelId;

    private ?string $currentModelId;

    public function __construct(
        private readonly AcpClient $acp,
        private readonly string $workingDirectory,
        private readonly string $requiredModeId,
        private readonly string $prompt,
        int $initialRequestId,
        private readonly ?string $requestedModelId = null,
        private readonly bool $stopOnComplete = true,
        ?string $existingSessionId = null,
        ?string $initialPhase = null,
        ?string $initialModelId = null,
        ?string $defaultModelId = null,
    ) {
        $this->pendingRequestId = $initialRequestId;
        $this->sessionId = $existingSessionId;
        $this->phase = $initialPhase ?? self::PHASE_INITIALIZING;
        $this->currentModelId = $initialModelId;
        $this->defaultModelId = $defaultModelId;
    }

    public function isFinished(): bool
    {
        return $this->phase === self::PHASE_FINISHED;
    }

    public function isPrompting(): bool
    {
        return $this->phase === self::PHASE_PROMPTING;
    }

    public function sessionId(): ?string
    {
        return $this->sessionId;
    }

    public function currentModelId(): ?string
    {
        return $this->currentModelId;
    }

    public function defaultModelId(): ?string
    {
        return $this->defaultModelId;
    }

    public function markFinished(): void
    {
        $this->phase = self::PHASE_FINISHED;
    }

    public function sendFollowUpPrompt(string $prompt): void
    {
        $this->sendPromptText($prompt);
    }

    public function sendCancel(): void
    {
        if ($this->sessionId === null) {
            return;
        }

        $this->acp->sendNotification('session/cancel', [
            'sessionId' => $this->sessionId,
        ]);
    }

    /**
     * Advance the ACP handshake/prompt state machine for a JSON-RPC response.
     *
     * Returns a terminal outcome array when the session finishes, or null while still running.
     *
     * @param  array<string, mixed>  $response
     * @return array{status: string, stop_reason: ?string, usage: ?array<string, mixed>, failure_reason: ?string}|null
     */
    public function handleRpcResponse(array $response, bool $cancelling = false): ?array
    {
        $id = $response['id'] ?? null;

        if ($id !== $this->pendingRequestId) {
            return null;
        }

        $error = $response['error'] ?? null;

        if (is_array($error)) {
            if ($this->phase === self::PHASE_SETTING_MODEL) {
                $this->sendPrompt();

                return null;
            }

            $message = is_string($error['message'] ?? null) ? $error['message'] : 'unknown ACP error';
            $failedPhase = $this->phase;
            $this->acp->stop();
            $this->markFinished();

            $reason = $failedPhase === self::PHASE_SETTING_MODE
                ? "Failed to set ACP session mode [{$this->requiredModeId}]: {$message}"
                : "ACP request failed during {$failedPhase}: {$message}";

            return [
                'status' => 'failed',
                'stop_reason' => null,
                'usage' => null,
                'failure_reason' => $reason,
            ];
        }

        $result = is_array($response['result'] ?? null) ? $response['result'] : [];

        if ($this->phase === self::PHASE_INITIALIZING) {
            $this->phase = self::PHASE_CREATING_SESSION;
            $this->pendingRequestId = $this->acp->sendRequest('session/new', [
                'cwd' => $this->workingDirectory,
                'mcpServers' => [],
            ]);

            return null;
        }

        if ($this->phase === self::PHASE_CREATING_SESSION) {
            $sessionId = $result['sessionId'] ?? null;

            if (! is_string($sessionId) || $sessionId === '') {
                $this->acp->stop();
                $this->markFinished();

                return [
                    'status' => 'failed',
                    'stop_reason' => null,
                    'usage' => null,
                    'failure_reason' => 'ACP session/new did not return a sessionId.',
                ];
            }

            $this->sessionId = $sessionId;
            $this->captureInitialModel($result);
            $this->phase = self::PHASE_SETTING_MODE;
            $this->pendingRequestId = $this->acp->sendRequest('session/set_mode', [
                'sessionId' => $this->sessionId,
                'modeId' => $this->requiredModeId,
            ]);

            return null;
        }

        if ($this->phase === self::PHASE_SETTING_MODE) {
            if ($this->requestedModelId !== null && $this->requestedModelId !== '') {
                $this->phase = self::PHASE_SETTING_MODEL;
                $this->pendingRequestId = $this->acp->sendRequest('session/set_model', [
                    'sessionId' => $this->sessionId,
                    'modelId' => $this->requestedModelId,
                ]);

                return null;
            }

            $this->sendPrompt();

            return null;
        }

        if ($this->phase === self::PHASE_SETTING_MODEL) {
            $this->currentModelId = $this->requestedModelId;
            $this->sendPrompt();

            return null;
        }

        if ($this->phase === self::PHASE_PROMPTING) {
            $stopReason = is_string($result['stopReason'] ?? null) ? $result['stopReason'] : 'end_turn';
            $usage = is_array($result['usage'] ?? null) ? $result['usage'] : null;
            $status = $cancelling || $stopReason === 'cancelled' ? 'cancelled' : 'completed';

            if ($this->stopOnComplete || $status !== 'completed') {
                $this->acp->stop();
            }

            $this->markFinished();

            return [
                'status' => $status,
                'stop_reason' => $stopReason,
                'usage' => $usage,
                'failure_reason' => null,
            ];
        }

        return null;
    }

    public function unexpectedExitReason(AcpPumpResultData $pump): string
    {
        $code = $pump->exitCode ?? -1;
        $stderr = trim($pump->stderrOutput);

        return $stderr !== ''
            ? "Agent process exited unexpectedly (code {$code}): {$stderr}"
            : "Agent process exited unexpectedly (code {$code}).";
    }

    private function sendPrompt(): void
    {
        $this->sendPromptText($this->prompt);
    }

    private function sendPromptText(string $prompt): void
    {
        $this->phase = self::PHASE_PROMPTING;
        $this->pendingRequestId = $this->acp->sendRequest('session/prompt', [
            'sessionId' => $this->sessionId,
            'prompt' => [
                ['type' => 'text', 'text' => $prompt],
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function captureInitialModel(array $result): void
    {
        $models = $result['models'] ?? null;

        if (! is_array($models)) {
            return;
        }

        $rawCurrent = $models['currentModelId'] ?? null;

        if (! is_string($rawCurrent) || trim($rawCurrent) === '') {
            return;
        }

        $modelId = trim($rawCurrent);
        $this->defaultModelId ??= $modelId;
        $this->currentModelId ??= $modelId;
    }
}
