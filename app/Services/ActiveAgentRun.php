<?php

namespace App\Services;

use App\Contracts\Clock;
use App\Exceptions\ServerRequestException;
use App\Services\Acp\AcpClient;
use App\Services\Acp\AcpPermissionOptions;
use App\Services\Acp\AcpSessionLifecycle;
use App\Services\Acp\AgentEventMapper;
use Carbon\CarbonImmutable;
use Throwable;

class ActiveAgentRun
{
    public const int MAX_EVENT_BATCH_SIZE = 100;

    public const int DECISION_TIMEOUT_SECONDS = 300;

    public const int CANCEL_GRACE_SECONDS = 10;

    public const int MAX_FINAL_FLUSH_ATTEMPTS = 3;

    private const string REQUIRED_MODE_ID = 'accept-edits';

    private readonly AcpSessionLifecycle $lifecycle;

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
    ) {
        $this->lifecycle = new AcpSessionLifecycle(
            acp: $acp,
            workingDirectory: $worktreeDir,
            requiredModeId: self::REQUIRED_MODE_ID,
            prompt: $prompt,
            initialRequestId: $initialRequestId,
        );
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
            $outcome = $this->lifecycle->handleRpcResponse($response, $this->cancelling);

            if ($outcome !== null) {
                $this->usage = $outcome['usage'];
                $this->markFinished($outcome['status'], $outcome['stop_reason'], $outcome['failure_reason']);
            }
        }

        if (! $this->isFinished() && ! $pump->running) {
            if ($this->cancelling) {
                $this->markFinished('cancelled', $this->stopReason ?? 'cancelled');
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
        if ($this->isFinished() || ! $this->lifecycle->isPrompting()) {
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
                $this->acp->sendResponse($pending['rpcId'], AcpPermissionOptions::rejectOutcome($pending['options']));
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
        $this->cancelling = true;
        $this->cancelRequestedAt = $now;
        $this->lifecycle->sendCancel();

        foreach ($this->pendingPermissions as $pending) {
            $this->acp->sendResponse($pending['rpcId'], [
                'outcome' => ['outcome' => 'cancelled'],
            ]);
        }

        $this->pendingPermissions = [];
    }

    private function markFinished(string $status, ?string $stopReason, ?string $failureReason = null): void
    {
        $this->lifecycle->markFinished();
        $this->finalStatus = $status;
        $this->stopReason = $stopReason;
        $this->failureReason = $failureReason;
    }
}
