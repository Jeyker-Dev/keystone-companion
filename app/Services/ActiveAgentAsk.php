<?php

namespace App\Services;

use App\Contracts\Clock;
use App\Enums\AgentKind;
use App\Exceptions\ServerRequestException;
use App\Services\Acp\AcpClient;
use App\Services\Acp\AcpPermissionOptions;
use App\Services\Acp\AcpSessionLifecycle;
use App\Services\Acp\AgentEventMapper;
use App\Services\Acp\AskToolUsageTracker;
use Carbon\CarbonImmutable;

class ActiveAgentAsk
{
    public const int TIMEOUT_SECONDS = 300;

    public const int DECISION_TIMEOUT_SECONDS = 300;

    public const int CANCEL_GRACE_SECONDS = 5;

    public const int MAX_CHUNK_BATCH_SIZE = 100;

    public const int MAX_CHUNK_REQUEST_BYTES = 32768;

    public const int MAX_FILES_READ = 50;

    public const int MAX_FILE_PATH_LENGTH = 500;

    public const int MAX_FAILURE_REASON_LENGTH = 1000;

    public const int MAX_FINAL_FLUSH_ATTEMPTS = 3;

    public const string TIMEOUT_FAILURE_REASON = 'The local agent timed out before finishing the reply.';

    public const string EMPTY_ANSWER_FOLLOWUP_PROMPT = 'Shell commands and tools were not available. Using only what you have already read (and more file reads if needed), write your answer to the question now.';

    public const string EMPTY_ANSWER_FAILURE_REASON = 'The agent ended without an answer.';

    public const string REQUIRED_MODE_ID = 'plan';

    private readonly AcpSessionLifecycle $lifecycle;

    private readonly AskToolUsageTracker $toolTracker;

    private readonly string $realRepoPath;

    private readonly CarbonImmutable $startedAt;

    private readonly CarbonImmutable $setupStartedAt;

    private CarbonImmutable $lastActivityAt;

    private ?CarbonImmutable $promptSentAt = null;

    private ?CarbonImmutable $finishedAt = null;

    private int $nextSequence = 1;

    /** @var list<array{sequence: int, text: string}> */
    private array $queuedChunks = [];

    /** @var list<string> */
    private array $filesRead = [];

    /**
     * @var array<string, array{
     *     rpcId: int|string,
     *     toolCall: array<string, mixed>,
     *     options: list<array{optionId: string, name: string, kind: string}>,
     *     requestedAt: CarbonImmutable,
     * }>
     */
    private array $pendingPermissions = [];

    /**
     * @var array<string, array{
     *     rpcId: int|string,
     *     title: string,
     *     kind: string,
     *     options: list<array{optionId: string, name: string, kind: string}>,
     * }>
     */
    private array $unreportedPermissions = [];

    private bool $cancelling = false;

    private bool $serverCancelled = false;

    private bool $hasAnswerText = false;

    private bool $emptyAnswerRetrySent = false;

    private bool $timedOut = false;

    private bool $chunkStreamRejected = false;

    private ?CarbonImmutable $cancelRequestedAt = null;

    private string $finalStatus = 'completed';

    /** @var array<string, mixed>|null */
    private ?array $usage = null;

    private ?string $failureReason = null;

    public function __construct(
        public readonly int $messageId,
        public readonly int $jobId,
        public readonly int $projectId,
        public readonly string $repoPath,
        string $prompt,
        private readonly AcpClient $acp,
        private readonly AgentEventMapper $eventMapper,
        private readonly KeystoneClient $client,
        private readonly Clock $clock,
        int $initialRequestId,
        public readonly int $conversationId = 0,
        private readonly ?string $requestedModelId = null,
        private readonly ?int $pickupMs = null,
        ?CarbonImmutable $setupStartedAt = null,
        ?string $existingSessionId = null,
        ?string $initialPhase = null,
        ?string $initialModelId = null,
        ?string $defaultModelId = null,
        private readonly string $requiredModeId = self::REQUIRED_MODE_ID,
        private readonly AgentKind $agentKind = AgentKind::Antigravity,
        private readonly ?string $requestedEffortId = null,
        ?string $initialEffortId = null,
    ) {
        $resolvedRepo = realpath($repoPath);
        $this->realRepoPath = $resolvedRepo !== false ? $resolvedRepo : $repoPath;
        $this->startedAt = $clock->now();
        $this->setupStartedAt = $setupStartedAt ?? $this->startedAt;
        $this->lastActivityAt = $this->startedAt;
        $this->toolTracker = new AskToolUsageTracker;
        $this->lifecycle = new AcpSessionLifecycle(
            acp: $acp,
            workingDirectory: $repoPath,
            requiredModeId: $this->requiredModeId,
            prompt: $prompt,
            initialRequestId: $initialRequestId,
            requestedModelId: $requestedModelId,
            stopOnComplete: false,
            existingSessionId: $existingSessionId,
            initialPhase: $initialPhase,
            initialModelId: $initialModelId,
            defaultModelId: $defaultModelId,
            agentKind: $this->agentKind,
            requestedEffortId: $this->requestedEffortId,
            initialEffortId: $initialEffortId,
        );

        if ($this->lifecycle->isPrompting()) {
            $this->promptSentAt = $this->clock->now();
        }
    }

    public function isFinished(): bool
    {
        return $this->lifecycle->isFinished();
    }

    public function hasPendingPermissions(): bool
    {
        return ! $this->isFinished()
            && ! $this->cancelling
            && $this->lifecycle->isPrompting()
            && $this->pendingPermissions !== [];
    }

    public function hasQueuedChunks(): bool
    {
        return ! $this->cancelling
            && ! $this->chunkStreamRejected
            && $this->queuedChunks !== [];
    }

    public function pump(string $serverUrl, string $token): void
    {
        if ($this->isFinished()) {
            return;
        }

        $now = $this->clock->now();

        if (! $this->cancelling && $this->pendingPermissions === [] && $this->lastActivityAt->diffInSeconds($now) >= self::TIMEOUT_SECONDS) {
            $this->beginTermination($now, self::TIMEOUT_FAILURE_REASON, timedOut: true);
        }

        if ($this->cancelling && $this->cancelRequestedAt !== null && $this->cancelRequestedAt->diffInSeconds($now) >= self::CANCEL_GRACE_SECONDS) {
            $this->acp->stop();
            $this->markFinished(
                $this->serverCancelled ? 'cancelled' : 'failed',
                $this->serverCancelled ? null : ($this->failureReason ?? 'Ask was cancelled.'),
            );

            return;
        }

        $pump = $this->acp->pump();

        foreach ($pump->notifications as $notification) {
            if (($notification['method'] ?? null) === 'session/update' && is_array($notification['params'] ?? null)) {
                $this->handleSessionUpdate($notification['params']);
            }
        }

        foreach ($pump->requests as $request) {
            if (($request['method'] ?? null) === 'session/request_permission') {
                $this->handlePermissionRequest($serverUrl, $token, $request, $now);
            }
        }

        foreach ($pump->responses as $response) {
            $wasPrompting = $this->lifecycle->isPrompting();
            $outcome = $this->lifecycle->handleRpcResponse($response, $this->cancelling);

            if (! $wasPrompting && $this->lifecycle->isPrompting()) {
                $this->promptSentAt = $this->clock->now();
            }

            if ($outcome !== null) {
                $this->usage = $outcome['usage'] ?? $this->usage;

                if ($this->serverCancelled) {
                    $this->markFinished('cancelled');
                } elseif ($this->timedOut || $this->cancelling) {
                    $this->markFinished('failed', $this->failureReason ?? 'Ask was cancelled.');
                } elseif ($outcome['status'] === 'cancelled') {
                    $this->markFinished('failed', 'The local agent cancelled the reply.');
                } elseif ($outcome['status'] === 'completed' && ! $this->hasAnswerText) {
                    if (! $this->emptyAnswerRetrySent && $outcome['stop_reason'] === 'end_turn') {
                        $this->emptyAnswerRetrySent = true;
                        $this->lifecycle->sendFollowUpPrompt(self::EMPTY_ANSWER_FOLLOWUP_PROMPT);
                    } else {
                        $this->markFinished('failed', self::EMPTY_ANSWER_FAILURE_REASON);
                    }
                } else {
                    $this->markFinished($outcome['status'], $outcome['failure_reason']);
                }
            }
        }

        if (! $this->isFinished() && ! $pump->running) {
            if ($this->serverCancelled) {
                $this->markFinished('cancelled');
            } elseif ($this->timedOut || $this->cancelling) {
                $this->markFinished('failed', $this->failureReason ?? 'Ask was cancelled.');
            } else {
                $this->markFinished('failed', $this->lifecycle->unexpectedExitReason($pump));
            }
        }
    }

    public function flushChunks(string $serverUrl, string $token): void
    {
        if ($this->cancelling || $this->chunkStreamRejected || $this->queuedChunks === []) {
            return;
        }

        try {
            BatchFlusher::flush(
                $this->queuedChunks,
                self::MAX_CHUNK_BATCH_SIZE,
                fn (array $batch) => $this->sendChunkBatch($serverUrl, $token, $batch),
                self::MAX_CHUNK_REQUEST_BYTES,
                static fn (array $chunk): int => strlen($chunk['text']),
            );
        } catch (ServerRequestException $exception) {
            // Non-transient 4xx errors (e.g. 409 already finished or 422 max size) stop streaming cleanly.
            $this->chunkStreamRejected = true;
            $this->queuedChunks = [];
            $this->acp->stop();
            $this->markFinished('failed', $exception->getMessage());
        }
    }

    public function pollDecisionsAndTimeouts(string $serverUrl, string $token): void
    {
        if ($this->isFinished() || $this->cancelling || ! $this->lifecycle->isPrompting()) {
            return;
        }

        $now = $this->clock->now();
        $this->expireLocalPermissions($now);
        $this->retryUnreportedPermissions($serverUrl, $token, $now);

        try {
            $decisions = $this->client->fetchAskDecisions($serverUrl, $token, $this->messageId);
        } catch (ServerRequestException $exception) {
            if ($exception->isTransient()) {
                return;
            }

            throw $exception;
        }

        if ($decisions->cancelRequested) {
            $this->beginServerCancellation($now);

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
                $this->toolTracker->recordPermissionOutcome($decision->acpRequestId, $pending['toolCall'], $decision->status);
                $this->lastActivityAt = $now;
                unset($this->pendingPermissions[$decision->acpRequestId]);

                continue;
            }

            if ($decision->status === 'expired') {
                $this->acp->sendResponse($pending['rpcId'], AcpPermissionOptions::rejectOutcome($pending['options']));
                $this->toolTracker->recordPermissionOutcome($decision->acpRequestId, $pending['toolCall'], 'denied');
                $this->lastActivityAt = $now;
                unset($this->pendingPermissions[$decision->acpRequestId]);
            }
        }
    }

    public function cancelGracefully(): void
    {
        if ($this->isFinished() || $this->cancelling) {
            return;
        }

        $this->beginTermination($this->clock->now(), 'Companion stopped before the ask finished.');
    }

    /**
     * @return array{status: string, failure_reason: ?string, files_read: list<string>}
     */
    public function finishAndReport(string $serverUrl, string $token): array
    {
        if (! $this->canStayWarm()) {
            $this->acp->stop();
        }

        if (! $this->chunkStreamRejected) {
            BatchFlusher::flushFinal(
                $this->queuedChunks,
                self::MAX_CHUNK_BATCH_SIZE,
                self::MAX_FINAL_FLUSH_ATTEMPTS,
                fn (array $batch) => $this->sendChunkBatch($serverUrl, $token, $batch),
                self::MAX_CHUNK_REQUEST_BYTES,
                static fn (array $chunk): int => strlen($chunk['text']),
            );
        }

        $payload = $this->buildFinishPayload();

        try {
            $this->client->finishAsk($serverUrl, $token, $this->messageId, $payload);
        } catch (ServerRequestException $exception) {
            if ($exception->isTransient()) {
                throw $exception;
            }

            $this->chunkStreamRejected = true;
            $this->acp->stop();
        }

        if (! $this->canStayWarm()) {
            $this->acp->stop();
        }

        return [
            'status' => $this->finalStatus,
            'failure_reason' => $this->failureReason,
            'files_read' => $this->filesRead,
        ];
    }

    public function takeWarmSession(CarbonImmutable $now): ?WarmAskSession
    {
        $sessionId = $this->lifecycle->sessionId();

        if (! $this->canStayWarm() || $sessionId === null || $this->conversationId <= 0) {
            $this->acp->stop();

            return null;
        }

        return new WarmAskSession(
            conversationId: $this->conversationId,
            projectId: $this->projectId,
            repoPath: $this->realRepoPath,
            modeId: $this->requiredModeId,
            acp: $this->acp,
            sessionId: $sessionId,
            defaultModelId: $this->lifecycle->defaultModelId(),
            currentModelId: $this->lifecycle->currentModelId(),
            lastCompletedMessageId: $this->messageId,
            lastUsedAt: $now,
            currentEffortId: $this->lifecycle->currentEffortId(),
        );
    }

    private function canStayWarm(): bool
    {
        return $this->finalStatus === 'completed'
            && ! $this->cancelling
            && ! $this->serverCancelled
            && ! $this->timedOut
            && ! $this->chunkStreamRejected
            && $this->lifecycle->sessionId() !== null
            && $this->acp->isRunning();
    }

    /**
     * @return array<string, mixed>
     */
    private function buildFinishPayload(): array
    {
        $payload = [
            'status' => $this->finalStatus,
            'usage' => $this->usage,
            'files_read' => $this->filesRead,
            'tools_used' => $this->toolTracker->buildToolsUsedPayload($this->filesRead),
        ];

        $modelUsed = $this->lifecycle->currentModelId();
        if ($modelUsed !== null && $modelUsed !== '') {
            $payload['model_used'] = $modelUsed;
        }

        if ($this->pickupMs !== null) {
            $payload['pickup_ms'] = $this->pickupMs;
        }

        if ($this->promptSentAt !== null) {
            $payload['setup_ms'] = (int) max(0, round($this->setupStartedAt->diffInMilliseconds($this->promptSentAt)));
            $finishedAt = $this->finishedAt ?? $this->clock->now();
            $payload['answer_ms'] = (int) max(0, round($this->promptSentAt->diffInMilliseconds($finishedAt)));
        }

        if ($this->finalStatus === 'failed') {
            $payload['failure_reason'] = $this->truncateReason($this->failureReason ?? 'The local agent failed to answer.');
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function handleSessionUpdate(array $params): void
    {
        if ($this->cancelling) {
            return;
        }

        $text = $this->eventMapper->extractMessageChunkText($params);

        if ($text !== null && $text !== '') {
            if (trim($text) !== '') {
                $this->hasAnswerText = true;
            }

            $this->enqueueChunkText($text);

            return;
        }

        foreach ($this->eventMapper->extractReadToolPaths($params) as $candidatePath) {
            if (count($this->filesRead) >= self::MAX_FILES_READ) {
                break;
            }

            $relative = RepoPathNormalizer::toRelative(
                $candidatePath,
                $this->repoPath,
                $this->realRepoPath,
                self::MAX_FILE_PATH_LENGTH,
            );

            if ($relative !== null && ! in_array($relative, $this->filesRead, true)) {
                $this->filesRead[] = $relative;
            }
        }

        $this->toolTracker->recordSessionUpdate($params);

        $update = $params['update'] ?? null;
        if (is_array($update) && ($update['sessionUpdate'] ?? null) === 'usage_update' && is_array($update['usage'] ?? null)) {
            $this->usage = $update['usage'];
        }
    }

    private function enqueueChunkText(string $text): void
    {
        $remaining = $text;

        while ($remaining !== '') {
            if (strlen($remaining) <= self::MAX_CHUNK_REQUEST_BYTES) {
                $this->queuedChunks[] = [
                    'sequence' => $this->nextSequence++,
                    'text' => $remaining,
                ];

                break;
            }

            $slice = mb_strcut($remaining, 0, self::MAX_CHUNK_REQUEST_BYTES, 'UTF-8');

            if ($slice === '') {
                $slice = substr($remaining, 0, self::MAX_CHUNK_REQUEST_BYTES);
            }

            $this->queuedChunks[] = [
                'sequence' => $this->nextSequence++,
                'text' => $slice,
            ];

            $remaining = substr($remaining, strlen($slice));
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

        $acpRequestId = mb_substr((string) $rawId, 0, 128);
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];
        $toolCall = is_array($params['toolCall'] ?? null) ? $params['toolCall'] : [];
        $rawInput = is_array($toolCall['rawInput'] ?? null) ? $toolCall['rawInput'] : [];

        $rawTitle = is_string($toolCall['title'] ?? null) && trim($toolCall['title']) !== ''
            ? trim($toolCall['title'])
            : (is_string($rawInput['command'] ?? null) && trim($rawInput['command']) !== ''
                ? trim($rawInput['command'])
                : 'Command approval');
        $title = mb_substr($rawTitle, 0, 500);

        $command = is_string($rawInput['command'] ?? null) && trim($rawInput['command']) !== ''
            ? mb_substr(trim($rawInput['command']), 0, 2000)
            : null;

        $rawKind = is_string($toolCall['kind'] ?? null) && trim($toolCall['kind']) !== ''
            ? trim($toolCall['kind'])
            : 'execute';
        $kind = mb_substr($rawKind, 0, 64);

        $options = AcpPermissionOptions::parse($params);

        if ($this->cancelling || $options === []) {
            if (! $this->cancelling) {
                $this->toolTracker->recordPermissionOutcome($acpRequestId, $toolCall, 'denied');
            }

            $this->acp->sendResponse($rawId, [
                'outcome' => ['outcome' => 'cancelled'],
            ]);

            return;
        }

        if (isset($this->pendingPermissions[$acpRequestId])) {
            return;
        }

        $this->pendingPermissions[$acpRequestId] = [
            'rpcId' => $rawId,
            'toolCall' => $toolCall,
            'options' => $options,
            'requestedAt' => $now,
        ];
        $this->lastActivityAt = $now;

        try {
            $this->client->reportAskPermission($serverUrl, $token, $this->messageId, $acpRequestId, $title, $kind, $options, $this->realRepoPath, $command);
        } catch (ServerRequestException $exception) {
            if ($exception->isTransient()) {
                $this->unreportedPermissions[$acpRequestId] = [
                    'rpcId' => $rawId,
                    'title' => $title,
                    'kind' => $kind,
                    'options' => $options,
                    'command' => $command,
                ];

                return;
            }

            if ($exception->statusCode() === 409) {
                unset($this->pendingPermissions[$acpRequestId]);
                $this->acp->sendResponse($rawId, [
                    'outcome' => ['outcome' => 'cancelled'],
                ]);

                return;
            }

            unset($this->pendingPermissions[$acpRequestId]);

            throw $exception;
        }
    }

    private function retryUnreportedPermissions(string $serverUrl, string $token, CarbonImmutable $now): void
    {
        foreach ($this->unreportedPermissions as $acpRequestId => $entry) {
            if (! isset($this->pendingPermissions[$acpRequestId])) {
                unset($this->unreportedPermissions[$acpRequestId]);

                continue;
            }

            try {
                $this->client->reportAskPermission(
                    $serverUrl,
                    $token,
                    $this->messageId,
                    $acpRequestId,
                    $entry['title'],
                    $entry['kind'],
                    $entry['options'],
                    $this->realRepoPath,
                    $entry['command'] ?? null,
                );
                $this->lastActivityAt = $now;
                unset($this->unreportedPermissions[$acpRequestId]);
            } catch (ServerRequestException $exception) {
                if ($exception->isTransient()) {
                    return;
                }

                unset($this->unreportedPermissions[$acpRequestId], $this->pendingPermissions[$acpRequestId]);

                if ($exception->statusCode() === 409) {
                    $this->acp->sendResponse($entry['rpcId'], [
                        'outcome' => ['outcome' => 'cancelled'],
                    ]);

                    continue;
                }

                throw $exception;
            }
        }
    }

    private function expireLocalPermissions(CarbonImmutable $now): void
    {
        foreach ($this->pendingPermissions as $acpRequestId => $pending) {
            if ($pending['requestedAt']->diffInSeconds($now) < self::DECISION_TIMEOUT_SECONDS) {
                continue;
            }

            $this->acp->sendResponse($pending['rpcId'], AcpPermissionOptions::rejectOutcome($pending['options']));
            $this->toolTracker->recordPermissionOutcome($acpRequestId, $pending['toolCall'], 'denied');
            $this->lastActivityAt = $now;
            unset($this->pendingPermissions[$acpRequestId], $this->unreportedPermissions[$acpRequestId]);
        }
    }

    /**
     * @param  list<array{sequence: int, text: string}>  $batch
     */
    private function sendChunkBatch(string $serverUrl, string $token, array $batch): void
    {
        $result = $this->client->appendAskChunks($serverUrl, $token, $this->messageId, $batch);

        if ($result->cancelRequested) {
            $this->beginServerCancellation($this->clock->now());
        }
    }

    private function beginServerCancellation(CarbonImmutable $now): void
    {
        $this->serverCancelled = true;
        $this->chunkStreamRejected = true;
        $this->queuedChunks = [];

        if ($this->isFinished()) {
            $this->finalStatus = 'cancelled';
            $this->failureReason = null;

            return;
        }

        $this->cancelActiveSession($now);
    }

    private function beginTermination(CarbonImmutable $now, string $reason, bool $timedOut = false): void
    {
        $this->timedOut = $this->timedOut || $timedOut;
        $this->failureReason = $reason;
        $this->cancelActiveSession($now);
    }

    private function cancelActiveSession(CarbonImmutable $now): void
    {
        if (! $this->cancelling) {
            $this->cancelling = true;
            $this->cancelRequestedAt = $now;
        }

        try {
            $this->lifecycle->sendCancel();
        } catch (\Throwable) {
            // Best-effort cancellation notification before process termination.
        }

        foreach ($this->pendingPermissions as $pending) {
            $this->acp->sendResponse($pending['rpcId'], [
                'outcome' => ['outcome' => 'cancelled'],
            ]);
        }

        $this->pendingPermissions = [];
        $this->unreportedPermissions = [];
    }

    private function markFinished(string $status, ?string $failureReason = null): void
    {
        $this->lifecycle->markFinished();
        $this->finishedAt ??= $this->clock->now();
        $this->finalStatus = $status;
        $this->failureReason = $failureReason !== null ? $this->truncateReason($failureReason) : null;

        if ($status !== 'completed') {
            $this->acp->stop();
        }
    }

    private function truncateReason(string $reason): string
    {
        $trimmed = trim($reason);

        if (mb_strlen($trimmed) <= self::MAX_FAILURE_REASON_LENGTH) {
            return $trimmed;
        }

        return mb_substr($trimmed, 0, self::MAX_FAILURE_REASON_LENGTH);
    }
}
