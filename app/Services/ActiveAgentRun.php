<?php

namespace App\Services;

use App\Contracts\Clock;
use App\Data\RunReplyData;
use App\Enums\AgentKind;
use App\Exceptions\ServerRequestException;
use App\Services\Acp\AcpClient;
use App\Services\Acp\AcpLauncher;
use App\Services\Acp\AcpPermissionOptions;
use App\Services\Acp\AcpSessionLifecycle;
use App\Services\Acp\AgentEventMapper;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

class ActiveAgentRun
{
    public const int MAX_EVENT_BATCH_SIZE = 100;

    public const int DECISION_TIMEOUT_SECONDS = 300;

    public const int CANCEL_GRACE_SECONDS = 10;

    public const int MAX_FINAL_FLUSH_ATTEMPTS = 3;

    public const int REPLIES_POLL_INTERVAL_SECONDS = 2;

    public const string WAITING_EXIT_FAILURE_REASON = 'Agent process stopped while waiting for a reply.';

    public const string BUILD_MODE_SWITCH_FAILURE_REASON = AcpSessionLifecycle::REPLY_MODE_SWITCH_FAILURE_REASON;

    /** Version 2 adds criteria_evidence to the finish payload. */
    public const int FINISH_CONTRACT_VERSION = 2;

    private const string REPLY_BUILD_MODE_ID = 'build';

    private readonly AcpSessionLifecycle $lifecycle;

    private readonly CriteriaEvidenceExtractor $criteriaEvidence;

    private int $nextSequence = 1;

    /** @var list<array{sequence: int, type: string, payload: array<string, mixed>}> */
    private array $queuedEvents = [];

    /** @var list<RunReplyData> */
    private array $queuedReplies = [];

    /**
     * @var array<string, array{
     *     rpcId: int|string,
     *     options: list<array{optionId: string, name: string, kind: string}>,
     *     requestedAt: CarbonImmutable,
     * }>
     */
    private array $pendingPermissions = [];

    private bool $cancelling = false;

    private bool $needsMarkWaiting = false;

    private bool $droppedByServer = false;

    private bool $reloadAttempted = false;

    private ?CarbonImmutable $cancelRequestedAt = null;

    private ?CarbonImmutable $nextRepliesPollAt = null;

    private string $finalStatus = 'completed';

    private ?string $stopReason = null;

    /** @var array<string, mixed>|null */
    private ?array $usage = null;

    private ?string $failureReason = null;

    private string $agentText = '';

    public function __construct(
        public readonly int $runId,
        public readonly int $jobId,
        public readonly string $branchName,
        public readonly string $worktreeDir,
        public readonly string $baseCommit,
        string $prompt,
        private readonly AcpClient $acp,
        private readonly AgentEventMapper $eventMapper,
        private readonly KeystoneClient $client,
        private readonly GitRepository $git,
        private readonly Clock $clock,
        int $initialRequestId,
        private readonly ?AcpLauncher $launcher = null,
        private readonly ?string $acpBinaryPath = null,
        private readonly AgentKind $agentKind = AgentKind::Antigravity,
    ) {
        $this->criteriaEvidence = new CriteriaEvidenceExtractor;
        $this->lifecycle = new AcpSessionLifecycle(
            acp: $acp,
            workingDirectory: $worktreeDir,
            requiredModeId: $agentKind->runStartModeId(),
            prompt: $prompt,
            initialRequestId: $initialRequestId,
            stopOnComplete: false,
            agentKind: $agentKind,
        );
    }

    public function isFinished(): bool
    {
        return $this->lifecycle->isFinished();
    }

    public function isDroppedByServer(): bool
    {
        return $this->droppedByServer;
    }

    public function hasPendingPermissions(): bool
    {
        return ! $this->isFinished()
            && ! $this->cancelling
            && ($this->lifecycle->isPrompting() || $this->lifecycle->isWaiting())
            && $this->pendingPermissions !== [];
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
            if (! $this->lifecycle->isLoadingSession()
                && ($notification['method'] ?? null) === 'session/update'
                && is_array($notification['params'] ?? null)
            ) {
                $this->agentText .= (string) $this->eventMapper->extractMessageChunkText($notification['params']);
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
            $wasReloading = $this->lifecycle->isReloading();
            $outcome = $this->lifecycle->handleRpcResponse($response, $this->cancelling);

            if ($wasReloading && $this->lifecycle->isWaiting()) {
                $this->reloadAttempted = false;
                $this->deliverNextQueuedReply();

                continue;
            }

            if ($outcome === null) {
                continue;
            }

            $this->usage = $outcome['usage'] ?? $this->usage;

            if ($outcome['status'] === 'completed' && $outcome['stop_reason'] === 'end_turn' && ! $this->cancelling) {
                $this->lifecycle->enterWaiting();

                if ($this->queuedReplies !== []) {
                    $this->deliverNextQueuedReply();

                    continue;
                }

                $this->nextRepliesPollAt = null;
                $this->flushEventsBestEffort($serverUrl, $token);

                if (! $this->isFinished()) {
                    $this->markWaitingOnServer($serverUrl, $token);
                }

                continue;
            }

            $this->markFinished($outcome['status'], $outcome['stop_reason'], $outcome['failure_reason']);
        }

        if (! $this->isFinished() && ! $pump->running) {
            if ($this->cancelling) {
                $this->markFinished('cancelled', $this->stopReason ?? 'cancelled');
            } elseif ($this->lifecycle->isWaiting()) {
                $this->handleProcessStoppedWhileWaiting();
            } elseif ($this->lifecycle->isReloading()) {
                $this->markFinished('failed', null, self::WAITING_EXIT_FAILURE_REASON);
            } elseif ($this->lifecycle->isSettingReplyMode()) {
                $this->markFinished('failed', null, self::BUILD_MODE_SWITCH_FAILURE_REASON);
            } else {
                $this->markFinished('failed', null, $this->lifecycle->unexpectedExitReason($pump));
            }
        }
    }

    public function flushEvents(string $serverUrl, string $token): void
    {
        BatchFlusher::flush(
            $this->queuedEvents,
            self::MAX_EVENT_BATCH_SIZE,
            fn (array $batch) => $this->client->appendRunEvents($serverUrl, $token, $this->runId, $batch),
        );
    }

    public function pollDecisionsAndTimeouts(string $serverUrl, string $token): void
    {
        if ($this->isFinished()) {
            return;
        }

        $isPrompting = $this->lifecycle->isPrompting();
        $isWaiting = $this->lifecycle->isWaiting();

        if (! $isPrompting && ! ($isWaiting && $this->pendingPermissions !== [])) {
            return;
        }

        $now = $this->clock->now();
        $this->expireLocalPermissions($now);

        try {
            $decisions = $this->client->fetchRunDecisions($serverUrl, $token, $this->runId);
        } catch (ServerRequestException $exception) {
            if ($this->isClosedRunStatus($exception)) {
                $this->dropRunClosedByServer();

                return;
            }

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
                $this->acp->sendResponse($pending['rpcId'], AcpPermissionOptions::rejectOutcome($pending['options']));
                unset($this->pendingPermissions[$decision->acpRequestId]);
            }
        }
    }

    public function pollReplies(string $serverUrl, string $token): void
    {
        if ($this->isFinished() || $this->cancelling || ! $this->lifecycle->isWaiting()) {
            return;
        }

        $now = $this->clock->now();

        if ($this->needsMarkWaiting) {
            $this->markWaitingOnServer($serverUrl, $token);

            if ($this->isFinished() || $this->needsMarkWaiting) {
                return;
            }
        }

        if ($this->nextRepliesPollAt !== null && $now->lt($this->nextRepliesPollAt)) {
            return;
        }

        $this->nextRepliesPollAt = $now->addSeconds(self::REPLIES_POLL_INTERVAL_SECONDS);

        try {
            $replies = $this->client->fetchRunReplies($serverUrl, $token, $this->runId);
        } catch (ServerRequestException $exception) {
            if ($this->isClosedRunStatus($exception)) {
                $this->dropRunClosedByServer();

                return;
            }

            if ($exception->isTransient()) {
                return;
            }

            throw $exception;
        }

        if ($replies->cancelRequested) {
            $this->beginCancellation($now);

            return;
        }

        foreach ($replies->replies as $reply) {
            $this->queuedReplies[] = $reply;
        }

        $this->deliverNextQueuedReply();
    }

    public function cancelGracefully(): void
    {
        if ($this->isFinished() || $this->cancelling) {
            return;
        }

        $this->beginCancellation($this->clock->now());
    }

    /**
     * @return array{status: string, dropped: bool, branch: string, worktree: string, failure_reason: ?string}
     */
    public function finishAndReport(string $serverUrl, string $token): array
    {
        if ($this->droppedByServer) {
            $this->acp->stop();

            return $this->droppedSummary();
        }

        $this->acp->stop();

        BatchFlusher::flushFinal(
            $this->queuedEvents,
            self::MAX_EVENT_BATCH_SIZE,
            self::MAX_FINAL_FLUSH_ATTEMPTS,
            fn (array $batch) => $this->client->appendRunEvents($serverUrl, $token, $this->runId, $batch),
        );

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
            'contract_version' => self::FINISH_CONTRACT_VERSION,
            'criteria_evidence' => $this->criteriaEvidence->extract($this->agentText, $diff),
        ];

        try {
            $this->client->finishRun($serverUrl, $token, $this->runId, $payload);
        } catch (ServerRequestException $exception) {
            if ($this->isClosedRunStatus($exception)) {
                $this->dropRunClosedByServer();

                return $this->droppedSummary();
            }

            throw $exception;
        }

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
            'dropped' => false,
            'branch' => $this->branchName,
            'worktree' => $this->worktreeDir,
            'failure_reason' => $this->failureReason,
        ];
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

        $options = AcpPermissionOptions::parse($params);

        if ($this->cancelling || $options === []) {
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

            $this->acp->sendResponse($pending['rpcId'], AcpPermissionOptions::rejectOutcome($pending['options']));
            unset($this->pendingPermissions[$acpRequestId]);
        }
    }

    private function beginCancellation(CarbonImmutable $now): void
    {
        $wasWaiting = $this->lifecycle->isWaiting();
        $this->cancelling = true;
        $this->cancelRequestedAt = $now;
        $this->queuedReplies = [];

        try {
            $this->lifecycle->sendCancel();
        } catch (Throwable) {
            // Best-effort cancellation notification before stopping the process.
        }

        foreach ($this->pendingPermissions as $pending) {
            $this->acp->sendResponse($pending['rpcId'], [
                'outcome' => ['outcome' => 'cancelled'],
            ]);
        }

        $this->pendingPermissions = [];

        if ($wasWaiting) {
            $this->acp->stop();
            $this->markFinished('cancelled', 'cancelled');
        }
    }

    private function deliverNextQueuedReply(): void
    {
        if (! $this->lifecycle->isWaiting() || $this->cancelling || $this->queuedReplies === []) {
            return;
        }

        $nextReply = array_shift($this->queuedReplies);

        try {
            if ($nextReply->modeId === self::REPLY_BUILD_MODE_ID) {
                $this->lifecycle->sendFollowUpPromptWithMode($nextReply->body, self::REPLY_BUILD_MODE_ID);

                return;
            }

            if ($nextReply->modeId !== null) {
                Log::warning("Ignoring unsupported reply mode_id [{$nextReply->modeId}] for agent run #{$this->runId}.");
            }

            $this->lifecycle->sendFollowUpPrompt($nextReply->body);
        } catch (Throwable) {
            array_unshift($this->queuedReplies, $nextReply);
            $this->handleProcessStoppedWhileWaiting();
        }
    }

    private function flushEventsBestEffort(string $serverUrl, string $token): void
    {
        try {
            $this->flushEvents($serverUrl, $token);
        } catch (ServerRequestException $exception) {
            if ($this->isClosedRunStatus($exception)) {
                $this->dropRunClosedByServer();

                return;
            }

            if ($exception->isTransient()) {
                return;
            }

            throw $exception;
        }
    }

    private function markWaitingOnServer(string $serverUrl, string $token): void
    {
        try {
            $this->client->markRunWaiting($serverUrl, $token, $this->runId);
            $this->needsMarkWaiting = false;
        } catch (ServerRequestException $exception) {
            if ($this->isClosedRunStatus($exception)) {
                $this->dropRunClosedByServer();

                return;
            }

            if ($exception->isTransient()) {
                $this->needsMarkWaiting = true;

                return;
            }

            throw $exception;
        }
    }

    private function handleProcessStoppedWhileWaiting(): void
    {
        if ($this->reloadAttempted
            || ! $this->lifecycle->supportsLoadSession()
            || $this->lifecycle->sessionId() === null
            || $this->launcher === null
            || $this->acpBinaryPath === null
        ) {
            $this->markFinished('failed', null, self::WAITING_EXIT_FAILURE_REASON);

            return;
        }

        $this->reloadAttempted = true;

        try {
            $initialRequestId = $this->launcher->reinitialize(
                $this->acp,
                $this->acpBinaryPath,
                $this->worktreeDir,
                $this->agentKind->acpArguments(),
            );
            $this->lifecycle->beginSessionReload($initialRequestId);
        } catch (Throwable) {
            $this->markFinished('failed', null, self::WAITING_EXIT_FAILURE_REASON);
        }
    }

    private function isClosedRunStatus(ServerRequestException $exception): bool
    {
        return in_array($exception->statusCode(), [404, 409], true);
    }

    private function dropRunClosedByServer(): void
    {
        $this->droppedByServer = true;
        $this->needsMarkWaiting = false;
        $this->queuedReplies = [];
        $this->acp->stop();
        $this->lifecycle->markFinished();
    }

    /**
     * @return array{status: string, dropped: bool, branch: string, worktree: string, failure_reason: ?string}
     */
    private function droppedSummary(): array
    {
        return [
            'status' => 'dropped',
            'dropped' => true,
            'branch' => $this->branchName,
            'worktree' => $this->worktreeDir,
            'failure_reason' => null,
        ];
    }

    private function markFinished(string $status, ?string $stopReason, ?string $failureReason = null): void
    {
        $this->lifecycle->markFinished();
        $this->finalStatus = $status;
        $this->stopReason = $stopReason;
        $this->failureReason = $failureReason;
    }
}
