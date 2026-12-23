<?php

namespace App\Services\Acp;

use App\Enums\AgentKind;

class AcpSessionLifecycle
{
    public const string PHASE_INITIALIZING = 'initializing';

    public const string PHASE_INITIALIZING_FOR_LOAD = 'initializing_for_load';

    public const string PHASE_CREATING_SESSION = 'creating_session';

    public const string PHASE_LOADING_SESSION = 'loading_session';

    public const string PHASE_SETTING_MODE = 'setting_mode';

    public const string PHASE_SETTING_REPLY_MODE = 'setting_reply_mode';

    public const string PHASE_SETTING_MODEL = 'setting_model';

    public const string PHASE_PROMPTING = 'prompting';

    public const string PHASE_WAITING = 'waiting';

    public const string PHASE_FINISHED = 'finished';

    public const string REPLY_MODE_SWITCH_FAILURE_REASON = 'Could not switch OpenCode to build mode.';

    private string $phase;

    private int $pendingRequestId;

    private ?string $sessionId;

    private bool $supportsLoadSession = false;

    private ?string $defaultModelId;

    private ?string $currentModelId;

    private ?string $currentEffortId;

    private ?string $pendingFollowUpPrompt = null;

    /** @var list<array{selection: string, value: string}> */
    private array $pendingSelections = [];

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
        private readonly AgentKind $agentKind = AgentKind::Antigravity,
        private readonly ?string $requestedEffortId = null,
        ?string $initialEffortId = null,
    ) {
        $this->pendingRequestId = $initialRequestId;
        $this->sessionId = $existingSessionId;
        $this->phase = $initialPhase ?? self::PHASE_INITIALIZING;
        $this->currentModelId = $initialModelId;
        $this->defaultModelId = $defaultModelId;
        $this->currentEffortId = $initialEffortId;
    }

    public function isFinished(): bool
    {
        return $this->phase === self::PHASE_FINISHED;
    }

    public function isPrompting(): bool
    {
        return $this->phase === self::PHASE_PROMPTING;
    }

    public function isWaiting(): bool
    {
        return $this->phase === self::PHASE_WAITING;
    }

    public function isSettingReplyMode(): bool
    {
        return $this->phase === self::PHASE_SETTING_REPLY_MODE;
    }

    public function isReloading(): bool
    {
        return $this->phase === self::PHASE_INITIALIZING_FOR_LOAD
            || $this->phase === self::PHASE_LOADING_SESSION;
    }

    public function isLoadingSession(): bool
    {
        return $this->phase === self::PHASE_LOADING_SESSION;
    }

    public function supportsLoadSession(): bool
    {
        return $this->supportsLoadSession;
    }

    public function sessionId(): ?string
    {
        return $this->sessionId;
    }

    public function currentModelId(): ?string
    {
        return $this->currentModelId;
    }

    public function currentEffortId(): ?string
    {
        return $this->currentEffortId;
    }

    public function defaultModelId(): ?string
    {
        return $this->defaultModelId;
    }

    public function markFinished(): void
    {
        $this->phase = self::PHASE_FINISHED;
    }

    public function enterWaiting(): void
    {
        $this->phase = self::PHASE_WAITING;
    }

    public function beginSessionReload(int $initialRequestId): void
    {
        $this->phase = self::PHASE_INITIALIZING_FOR_LOAD;
        $this->pendingRequestId = $initialRequestId;
    }

    public function sendFollowUpPrompt(string $prompt): void
    {
        $this->sendPromptText($prompt);
    }

    public function sendFollowUpPromptWithMode(string $prompt, string $modeId): void
    {
        $requestId = $this->acp->sendRequest('session/set_mode', [
            'sessionId' => $this->sessionId,
            'modeId' => $modeId,
        ]);

        $this->pendingRequestId = $requestId;
        $this->pendingFollowUpPrompt = $prompt;
        $this->phase = self::PHASE_SETTING_REPLY_MODE;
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
            $this->pendingFollowUpPrompt = null;
            $this->acp->stop();
            $this->markFinished();

            $reason = match ($failedPhase) {
                self::PHASE_SETTING_MODE => "Failed to set ACP session mode [{$this->requiredModeId}]: {$message}",
                self::PHASE_SETTING_REPLY_MODE => self::REPLY_MODE_SWITCH_FAILURE_REASON,
                self::PHASE_INITIALIZING_FOR_LOAD, self::PHASE_LOADING_SESSION => "Agent process stopped while waiting for a reply; ACP request failed during {$failedPhase}: {$message}",
                default => "ACP request failed during {$failedPhase}: {$message}",
            };

            return [
                'status' => 'failed',
                'stop_reason' => null,
                'usage' => null,
                'failure_reason' => $reason,
            ];
        }

        $result = is_array($response['result'] ?? null) ? $response['result'] : [];

        if ($this->phase === self::PHASE_INITIALIZING) {
            $this->supportsLoadSession = $this->hasLoadSessionCapability($result);
            $this->phase = self::PHASE_CREATING_SESSION;
            $this->pendingRequestId = $this->acp->sendRequest('session/new', [
                'cwd' => $this->workingDirectory,
                'mcpServers' => [],
            ]);

            return null;
        }

        if ($this->phase === self::PHASE_INITIALIZING_FOR_LOAD) {
            $this->supportsLoadSession = $this->hasLoadSessionCapability($result);

            if (! $this->supportsLoadSession || $this->sessionId === null || $this->sessionId === '') {
                $this->acp->stop();
                $this->markFinished();

                return [
                    'status' => 'failed',
                    'stop_reason' => null,
                    'usage' => null,
                    'failure_reason' => 'Agent process stopped while waiting for a reply; session/load is not supported.',
                ];
            }

            $this->phase = self::PHASE_LOADING_SESSION;
            $this->pendingRequestId = $this->acp->sendRequest('session/load', [
                'sessionId' => $this->sessionId,
                'cwd' => $this->workingDirectory,
                'mcpServers' => [],
            ]);

            return null;
        }

        if ($this->phase === self::PHASE_LOADING_SESSION) {
            $this->phase = self::PHASE_WAITING;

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
            $this->pendingSelections = $this->requestedSelections();

            if ($this->pendingSelections === []) {
                $this->sendPrompt();

                return null;
            }

            $this->sendNextSelection();

            return null;
        }

        if ($this->phase === self::PHASE_SETTING_REPLY_MODE) {
            $prompt = $this->pendingFollowUpPrompt;
            $this->pendingFollowUpPrompt = null;

            if ($cancelling || $prompt === null) {
                $this->acp->stop();
                $this->markFinished();

                return [
                    'status' => 'cancelled',
                    'stop_reason' => 'cancelled',
                    'usage' => null,
                    'failure_reason' => null,
                ];
            }

            $this->sendPromptText($prompt);

            return null;
        }

        if ($this->phase === self::PHASE_SETTING_MODEL) {
            if ($this->pendingSelections !== []) {
                $this->sendNextSelection();

                return null;
            }

            if ($this->requestedModelId !== null) {
                $this->currentModelId = $this->requestedModelId;
            }

            if ($this->requestedEffortId !== null) {
                $this->currentEffortId = $this->requestedEffortId;
            }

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
    private function hasLoadSessionCapability(array $result): bool
    {
        $capabilities = $result['agentCapabilities'] ?? null;

        return is_array($capabilities) && ($capabilities['loadSession'] ?? false) === true;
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

    /**
     * @return list<array{selection: string, value: string}>
     */
    private function requestedSelections(): array
    {
        $selections = [];

        $modelId = $this->requestedModelId ?? $this->agentKind->defaultModelId();

        if ($modelId !== null && $modelId !== '') {
            $selections[] = ['selection' => 'model', 'value' => $modelId];
        }

        if ($this->requestedEffortId !== null && $this->agentKind->supportsEffort()) {
            $selections[] = ['selection' => $this->agentKind->effortConfigId(), 'value' => $this->requestedEffortId];
        }

        return $selections;
    }

    private function sendNextSelection(): void
    {
        $selection = array_shift($this->pendingSelections);
        $this->phase = self::PHASE_SETTING_MODEL;

        $request = $this->agentKind->selectionRequest(
            (string) $this->sessionId,
            $selection['selection'],
            $selection['value'],
        );
        $this->pendingRequestId = $this->acp->sendRequest($request['method'], $request['params']);
    }
}
