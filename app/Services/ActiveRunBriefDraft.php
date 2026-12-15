<?php

namespace App\Services;

use App\Contracts\Clock;
use App\Exceptions\ServerRequestException;
use App\Services\Acp\AcpClient;
use App\Services\Acp\AcpPermissionOptions;
use App\Services\Acp\AcpSessionLifecycle;
use App\Services\Acp\AgentEventMapper;
use Carbon\CarbonImmutable;

class ActiveRunBriefDraft
{
    public const int TIMEOUT_SECONDS = 100;

    public const int MAX_FAILURE_REASON_LENGTH = 200;

    public const string TIMEOUT_FAILURE_REASON = 'The local agent timed out before finishing the brief.';

    public const string EMPTY_TEXT_FAILURE_REASON = 'The agent returned no text.';

    public const string STOPPED_FAILURE_REASON = 'The companion stopped before the brief finished.';

    public const string CLOSED_BY_SERVER = 'closed';

    public const string REJECTED_BY_SERVER = 'rejected';

    private readonly CarbonImmutable $startedAt;

    private string $text = '';

    private ?string $content = null;

    private ?string $failureReason = null;

    private bool $finished = false;

    public function __construct(
        public readonly int $runBriefId,
        private readonly AcpClient $acp,
        private readonly AgentEventMapper $eventMapper,
        private readonly AcpSessionLifecycle $lifecycle,
        private readonly Clock $clock,
        private readonly string $scratchDirectory,
    ) {
        $this->startedAt = $clock->now();
    }

    public function isFinished(): bool
    {
        return $this->finished;
    }

    public function pump(): void
    {
        if ($this->finished) {
            return;
        }

        if ($this->startedAt->diffInSeconds($this->clock->now()) >= self::TIMEOUT_SECONDS) {
            $this->fail(self::TIMEOUT_FAILURE_REASON);

            return;
        }

        $pump = $this->acp->pump();

        foreach ($pump->notifications as $notification) {
            $params = $notification['params'] ?? null;

            if (($notification['method'] ?? null) === 'session/update' && is_array($params)) {
                $chunk = $this->eventMapper->extractMessageChunkText($params);

                if ($chunk !== null) {
                    $this->text .= $chunk;
                }
            }
        }

        foreach ($pump->requests as $request) {
            if (($request['method'] ?? null) === 'session/request_permission') {
                $this->denyPermission($request);
            }
        }

        foreach ($pump->responses as $response) {
            $outcome = $this->lifecycle->handleRpcResponse($response);

            if ($outcome === null) {
                continue;
            }

            if ($outcome['status'] === 'completed') {
                $this->complete();
            } else {
                $this->fail($outcome['failure_reason'] ?? 'The local agent cancelled the brief.');
            }

            return;
        }

        if (! $pump->running) {
            $this->fail($this->lifecycle->unexpectedExitReason($pump));
        }
    }

    public function cancel(): void
    {
        if ($this->finished) {
            return;
        }

        $this->fail(self::STOPPED_FAILURE_REASON);
    }

    /**
     * Posts the outcome to Keystone. Transient errors are rethrown so the loop retries on its next tick.
     *
     * @return string The run brief status Keystone reports, or a CLOSED_BY_SERVER / REJECTED_BY_SERVER marker.
     */
    public function finishAndReport(KeystoneClient $client, string $serverUrl, string $token): string
    {
        $this->acp->stop();

        try {
            $status = $client->finishRunBriefDraft($serverUrl, $token, $this->runBriefId, $this->buildFinishPayload());
        } catch (ServerRequestException $exception) {
            if ($exception->isTransient()) {
                throw $exception;
            }

            $this->removeScratchDirectory();

            return $exception->statusCode() === 404 ? self::CLOSED_BY_SERVER : self::REJECTED_BY_SERVER;
        }

        $this->removeScratchDirectory();

        return $status;
    }

    public function expectedStatusAfterFinish(): string
    {
        return $this->failureReason === null ? 'draft' : 'failed';
    }

    /**
     * @return array{status: string, content?: string, sources?: list<int>, failure_reason?: string}
     */
    private function buildFinishPayload(): array
    {
        if ($this->failureReason !== null) {
            return ['status' => 'failed', 'failure_reason' => $this->failureReason];
        }

        return ['status' => 'completed', 'content' => (string) $this->content, 'sources' => []];
    }

    private function complete(): void
    {
        $content = trim($this->text);

        if ($content === '') {
            $this->fail(self::EMPTY_TEXT_FAILURE_REASON);

            return;
        }

        $this->content = $content;
        $this->finished = true;
        $this->acp->stop();
    }

    private function fail(string $reason): void
    {
        $this->failureReason = mb_substr($reason, 0, self::MAX_FAILURE_REASON_LENGTH);
        $this->finished = true;
        $this->acp->stop();
    }

    /**
     * Denies by selecting a reject option (or cancelling when none exists); never approves.
     *
     * @param  array<string, mixed>  $request
     */
    private function denyPermission(array $request): void
    {
        $rawId = $request['id'] ?? null;

        if (! is_string($rawId) && ! is_int($rawId)) {
            return;
        }

        $params = is_array($request['params'] ?? null) ? $request['params'] : [];

        $this->acp->sendResponse($rawId, AcpPermissionOptions::rejectOutcome(AcpPermissionOptions::parse($params)));
    }

    private function removeScratchDirectory(): void
    {
        @rmdir($this->scratchDirectory);
    }
}
