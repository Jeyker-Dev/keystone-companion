<?php

namespace App\Services;

use App\Contracts\Clock;
use App\Exceptions\ServerRequestException;
use App\Services\Acp\AcpClient;
use App\Services\Acp\AgentEventMapper;
use Carbon\CarbonImmutable;
use Throwable;

class ActiveAgentRun
{
    public const int MAX_EVENT_BATCH_SIZE = 100;

    public const int DECISION_TIMEOUT_SECONDS = 300;

    public const int CANCEL_GRACE_SECONDS = 10;

    public const int MAX_FINAL_FLUSH_ATTEMPTS = 3;

    private const string PHASE_INITIALIZING = 'initializing';

    private const string PHASE_CREATING_SESSION = 'creating_session';

    private const string PHASE_SETTING_MODE = 'setting_mode';

    private const string PHASE_PROMPTING = 'prompting';

    private const string PHASE_FINISHED = 'finished';

    private const string REQUIRED_MODE_ID = 'accept-edits';

    private string $phase = self::PHASE_INITIALIZING;

    private int $pendingRequestId;

    private ?string $sessionId = null;

    private int $nextSequence = 1;

    /** @var list<array{sequence: int, type: string, payload: array<string, mixed>}> */
    private array $queuedEvents = [];

    /**
     * @var array<string, array{
     *     rpcId: int|string,
     *     options: list<array{optionId: string, name: string, kind: string}>,
     *     requestedAt: CarbonImmutable,
     * }>
     */
    private array $pendingPermissions = [];

    private bool $cancelling = false;

    private ?CarbonImmutable $cancelRequestedAt = null;

    private string $finalStatus = 'completed';

    private ?string $stopReason = null;

    /** @var array<string, mixed>|null */
    private ?array $usage = null;

    private ?string $failureReason = null;

    private bool $decisionsAllowed = false;

    public function __construct(
        public readonly int $runId,
        public readonly int $jobId,
        public readonly string $branchName,
        public readonly string $worktreeDir,
        public readonly string $baseCommit,
        private readonly string $prompt,
        private readonly AcpClient $acp,
        private readonly AgentEventMapper $eventMapper,
        private readonly KeystoneClient $client,
        private readonly GitRepository $git,
        private readonly Clock $clock,
        int $initialRequestId,
    ) {
        $this->pendingRequestId = $initialRequestId;
    }

    public function isFinished(): bool
    {
        return $this->phase === self::PHASE_FINISHED;
    }

    public function pump(string $serverUrl, string $token): void
    {
        if ($this->isFinished()) {
            return;
        }

        $now = $this->clock->now();

        if ($this->cancelling && $this->cancelRequestedAt !== null && $this->cancelRequestedAt->diffInSeconds($now) >= self::CANCEL_GRACE_SECONDS) {
            $this->acp->stop();
            $this->markFinished('cancelled', $this->stopReason ?? 'cancelled');

            return;
        }

        $pump = $this->acp->pump();

        foreach ($pump->notifications as $notification) {
            if (($notification['method'] ?? null) === 'session/update' && is_array($notification['params'] ?? null)) {
                $mapped = $this->eventMapper->mapSessionUpdate($notification['params']);

                if ($mapped !== null) {
                    $this->queuedEvents[] = [
                        'sequence' => $this->nextSequence++,
                        'type' => $mapped['type'],
                        'payload' => $mapped['payload'],
                    ];
                }
            }
        }

        foreach ($pump->requests as $request) {
            if (($request['method'] ?? null) === 'session/request_permission') {
                $this->handlePermissionRequest($serverUrl, $token, $request, $now);
            }
        }

        foreach ($pump->responses as $response) {
            $this->handleRpcResponse($response);
        }

        if (! $this->isFinished() && ! $pump->running) {
            if ($this->cancelling) {
                $this->markFinished('cancelled', $this->stopReason ?? 'cancelled');
            } else {
                $code = $pump->exitCode ?? -1;
                $stderr = trim($pump->stderrOutput);
                $reason = $stderr !== ''
                    ? "Agent process exited unexpectedly (code {$code}): {$stderr}"
                    : "Agent process exited unexpectedly (code {$code}).";
                $this->markFinished('failed', null, $reason);
            }
        }
    }

    public function flushEvents(string $serverUrl, string $token): void
    {
        while ($this->queuedEvents !== []) {
            $batch = array_slice($this->queuedEvents, 0, self::MAX_EVENT_BATCH_SIZE);

            try {
                $this->client->appendRunEvents($serverUrl, $token, $this->runId, $batch);
            } catch (ServerRequestException $exception) {
                if ($exception->isTransient()) {
                    return;
                }

                throw $exception;
            }

            array_splice($this->queuedEvents, 0, count($batch));
        }
    }

    public function pollDecisionsAndTimeouts(string $serverUrl, string $token): void
    {
        if ($this->isFinished() || ! $this->decisionsAllowed) {
            return;
        }

        $now = $this->clock->now();
        $this->expireLocalPermissions($now);

        try {
            $decisions = $this->client->fetchRunDecisions($serverUrl, $token, $this->runId);
        } catch (ServerRequestException $exception) {
            if ($exception->isTransient()) {
                return;
            }

            throw $exception;
        }

        if ($decisions->cancelRequested && ! $this->cancelling) {
            $this->beginCancellation($now);

            return;
        }

        foreach ($decisions->decisions as $decision) {
            $pending = $this->pendingPermissions[$decision->acpRequestId] ?? null;

            if ($pending === null) {
                continue;
            }

            if (($decision->status === 'allowed' || $decision->status === 'denied') && $decision->chosenOptionId !== null) {
                $this->acp->sendResponse($pending['rpcId'], [
                    'outcome' => [
                        'outcome' => 'selected',
                        'optionId' => $decision->chosenOptionId,
                    ],
                ]);
                unset($this->pendingPermissions[$decision->acpRequestId]);

                continue;
            }

            if ($decision->status === 'expired') {
                $this->acp->sendResponse($pending['rpcId'], $this->rejectOutcome($pending['options']));
                unset($this->pendingPermissions[$decision->acpRequestId]);
            }
        }
    }

    public function cancelGracefully(): void
    {
        if ($this->isFinished() || $this->cancelling) {
            return;
        }

        $this->beginCancellation($this->clock->now());
    }

    /**
     * @return array{status: string, branch: string, worktree: string, failure_reason: ?string}
     */
    public function finishAndReport(string $serverUrl, string $token): array
    {
        $this->acp->stop();

        $remainingAttempts = self::MAX_FINAL_FLUSH_ATTEMPTS;

        while ($this->queuedEvents !== [] && $remainingAttempts > 0) {
            $remainingAttempts--;

            try {
                $this->flushEvents($serverUrl, $token);
            } catch (ServerRequestException) {
                // Continue to report terminal run status even if final event flush failed.
                break;
            }
        }

        $diffStat = null;
        $diff = null;

        if ($this->finalStatus !== 'failed') {
            try {
                $this->git->commitAllIfChanged(
                    $this->worktreeDir,
                    "chore(keystone): agent run {$this->runId}",
                );
                $diffStat = $this->git->diffStat($this->worktreeDir, $this->baseCommit);
                $diff = $this->git->unifiedDiff($this->worktreeDir, $this->baseCommit);
            } catch (Throwable $exception) {
                $this->finalStatus = 'failed';
                $this->failureReason = $exception->getMessage();
            }
        }

        $payload = [
            'status' => $this->finalStatus,
            'stop_reason' => $this->stopReason,
            'usage' => $this->usage,
            'diff_stat' => $diffStat,
            'diff' => $diff,
            'failure_reason' => $this->failureReason,
        ];

        $this->client->finishRun($serverUrl, $token, $this->runId, $payload);

        try {
            if ($this->finalStatus === 'completed') {
                $this->client->completeJob($serverUrl, $token, $this->jobId, [
                    'agent_run_id' => $this->runId,
                    'status' => $this->finalStatus,
                ]);
            } else {
                $this->client->failJob(
                    $serverUrl,
                    $token,
                    $this->jobId,
                    $this->failureReason ?? "Agent run {$this->finalStatus}.",
                );
            }
        } catch (ServerRequestException) {
            // Best-effort companion job status sync after run finish succeeded.
        }

        return [
            'status' => $this->finalStatus,
            'branch' => $this->branchName,
            'worktree' => $this->worktreeDir,
            'failure_reason' => $this->failureReason,
        ];
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function handleRpcResponse(array $response): void
    {
        $id = $response['id'] ?? null;

        if ($id !== $this->pendingRequestId) {
            return;
        }

        $error = $response['error'] ?? null;

        if (is_array($error)) {
            $message = is_string($error['message'] ?? null) ? $error['message'] : 'unknown ACP error';

            if ($this->phase === self::PHASE_SETTING_MODE) {
                $this->acp->stop();
                $this->markFinished(
                    'failed',
                    null,
                    'Failed to set ACP session mode ['.self::REQUIRED_MODE_ID."]: {$message}",
                );

                return;
            }

            $this->acp->stop();
            $this->markFinished('failed', null, "ACP request failed during {$this->phase}: {$message}");

            return;
        }

        $result = is_array($response['result'] ?? null) ? $response['result'] : [];

        if ($this->phase === self::PHASE_INITIALIZING) {
            $this->phase = self::PHASE_CREATING_SESSION;
            $this->pendingRequestId = $this->acp->sendRequest('session/new', [
                'cwd' => $this->worktreeDir,
                'mcpServers' => [],
            ]);

            return;
        }

        if ($this->phase === self::PHASE_CREATING_SESSION) {
            $sessionId = $result['sessionId'] ?? null;

            if (! is_string($sessionId) || $sessionId === '') {
                $this->acp->stop();
                $this->markFinished('failed', null, 'ACP session/new did not return a sessionId.');

                return;
            }

            $this->sessionId = $sessionId;
            $this->phase = self::PHASE_SETTING_MODE;
            $this->pendingRequestId = $this->acp->sendRequest('session/set_mode', [
                'sessionId' => $this->sessionId,
                'modeId' => self::REQUIRED_MODE_ID,
            ]);

            return;
        }

        if ($this->phase === self::PHASE_SETTING_MODE) {
            $this->phase = self::PHASE_PROMPTING;
            $this->decisionsAllowed = true;
            $this->pendingRequestId = $this->acp->sendRequest('session/prompt', [
                'sessionId' => $this->sessionId,
                'prompt' => [
                    ['type' => 'text', 'text' => $this->prompt],
                ],
            ]);

            return;
        }

        if ($this->phase === self::PHASE_PROMPTING) {
            $stopReason = is_string($result['stopReason'] ?? null) ? $result['stopReason'] : 'end_turn';
            $usage = is_array($result['usage'] ?? null) ? $result['usage'] : null;

            $this->usage = $usage;
            $this->acp->stop();

            $finalStatus = $this->cancelling || $stopReason === 'cancelled' ? 'cancelled' : 'completed';
            $this->markFinished($finalStatus, $stopReason);
        }
    }

    /**
     * @param  array<string, mixed>  $request
     */
    private function handlePermissionRequest(string $serverUrl, string $token, array $request, CarbonImmutable $now): void
    {
        $rawId = $request['id'] ?? null;

        if (! is_string($rawId) && ! is_int($rawId)) {
            return;
        }

        $acpRequestId = (string) $rawId;
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];
        $toolCall = is_array($params['toolCall'] ?? null) ? $params['toolCall'] : [];

        $title = is_string($toolCall['title'] ?? null) && trim($toolCall['title']) !== ''
            ? trim($toolCall['title'])
            : 'Command approval';
        $kind = is_string($toolCall['kind'] ?? null) && trim($toolCall['kind']) !== ''
            ? trim($toolCall['kind'])
            : 'execute';

        $options = [];
        foreach (is_array($params['options'] ?? null) ? $params['options'] : [] as $option) {
            if (! is_array($option) || ! isset($option['optionId'], $option['name'], $option['kind'])) {
                continue;
            }

            $options[] = [
                'optionId' => (string) $option['optionId'],
                'name' => (string) $option['name'],
                'kind' => (string) $option['kind'],
            ];
        }

        if ($this->cancelling) {
            $this->acp->sendResponse($rawId, [
                'outcome' => ['outcome' => 'cancelled'],
            ]);

            return;
        }

        if ($options === []) {
            $this->acp->sendResponse($rawId, [
                'outcome' => ['outcome' => 'cancelled'],
            ]);

            return;
        }

        $this->client->reportRunPermission($serverUrl, $token, $this->runId, $acpRequestId, $title, $kind, $options);

        $this->pendingPermissions[$acpRequestId] = [
            'rpcId' => $rawId,
            'options' => $options,
            'requestedAt' => $now,
        ];
    }

    private function expireLocalPermissions(CarbonImmutable $now): void
    {
        foreach ($this->pendingPermissions as $acpRequestId => $pending) {
            if ($pending['requestedAt']->diffInSeconds($now) < self::DECISION_TIMEOUT_SECONDS) {
                continue;
            }

            $this->acp->sendResponse($pending['rpcId'], $this->rejectOutcome($pending['options']));
            unset($this->pendingPermissions[$acpRequestId]);
        }
    }

    private function beginCancellation(CarbonImmutable $now): void
    {
        $this->cancelling = true;
        $this->cancelRequestedAt = $now;

        if ($this->sessionId !== null) {
            $this->acp->sendNotification('session/cancel', [
                'sessionId' => $this->sessionId,
            ]);
        }

        foreach ($this->pendingPermissions as $pending) {
            $this->acp->sendResponse($pending['rpcId'], [
                'outcome' => ['outcome' => 'cancelled'],
            ]);
        }

        $this->pendingPermissions = [];
    }

    /**
     * @param  list<array{optionId: string, name: string, kind: string}>  $options
     * @return array<string, mixed>
     */
    private function rejectOutcome(array $options): array
    {
        foreach ($options as $option) {
            if ($option['kind'] === 'reject_once') {
                return [
                    'outcome' => [
                        'outcome' => 'selected',
                        'optionId' => $option['optionId'],
                    ],
                ];
            }
        }

        foreach ($options as $option) {
            if (str_starts_with($option['kind'], 'reject')) {
                return [
                    'outcome' => [
                        'outcome' => 'selected',
                        'optionId' => $option['optionId'],
                    ],
                ];
            }
        }

        return [
            'outcome' => ['outcome' => 'cancelled'],
        ];
    }

    private function markFinished(string $status, ?string $stopReason, ?string $failureReason = null): void
    {
        $this->phase = self::PHASE_FINISHED;
        $this->finalStatus = $status;
        $this->stopReason = $stopReason;
        $this->failureReason = $failureReason;
    }
}
