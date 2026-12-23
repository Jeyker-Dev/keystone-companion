<?php

namespace App\Services;

use App\Data\AgentRunDetailData;
use App\Data\AppendAskChunksResultData;
use App\Data\CompanionAskDetailData;
use App\Data\CompanionJobData;
use App\Data\DetectedAgentData;
use App\Data\DeviceIdentityData;
use App\Data\HeartbeatResponseData;
use App\Data\JobsPollResponseData;
use App\Data\PairingPollResultData;
use App\Data\RunDecisionsData;
use App\Data\RunPermissionDecisionData;
use App\Data\RunRepliesData;
use App\Data\RunReplyData;
use App\Data\RunWaitingData;
use App\Data\StartedPairingData;
use App\Enums\PairingStatus;
use App\Exceptions\JobConflictException;
use App\Exceptions\JobNotFoundException;
use App\Exceptions\ServerRequestException;
use App\Exceptions\UnauthorizedDeviceException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

class KeystoneClient
{
    public const int CONNECT_TIMEOUT_SECONDS = 5;

    public const int REQUEST_TIMEOUT_SECONDS = 15;

    public const int DEFAULT_HEARTBEAT_INTERVAL_SECONDS = 15;

    public const int DEFAULT_JOBS_POLL_INTERVAL_SECONDS = 3;

    public function __construct(
        private readonly HttpFactory $http,
    ) {}

    public function startPairing(
        string $serverUrl,
        string $deviceName,
        string $platform,
        string $version,
    ): StartedPairingData {
        $response = $this->send(
            fn (): Response => $this->baseRequest($serverUrl)->post('/api/companion/pairings', [
                'name' => $deviceName,
                'platform' => $platform,
                'version' => $version,
            ]),
            'starting pairing',
        );

        if (! $response->successful()) {
            throw ServerRequestException::fromStatus($response->status(), 'starting pairing');
        }

        $body = $response->json();

        if (! is_array($body)
            || ! is_string($body['user_code'] ?? null)
            || ! is_string($body['device_code'] ?? null)
            || ! is_string($body['verification_url'] ?? null)
        ) {
            throw ServerRequestException::invalidPayload('starting pairing');
        }

        return new StartedPairingData(
            userCode: $body['user_code'],
            deviceCode: $body['device_code'],
            verificationUrl: $body['verification_url'],
            expiresIn: (int) ($body['expires_in'] ?? 600),
            interval: max(1, (int) ($body['interval'] ?? 5)),
        );
    }

    public function pollPairing(string $serverUrl, string $deviceCode): PairingPollResultData
    {
        $response = $this->send(
            fn (): Response => $this->baseRequest($serverUrl)->post('/api/companion/pairings/poll', [
                'device_code' => $deviceCode,
            ]),
            'polling pairing status',
        );

        if (! $response->successful()) {
            throw ServerRequestException::fromStatus($response->status(), 'polling pairing status');
        }

        $body = $response->json();
        $status = is_array($body) && is_string($body['status'] ?? null)
            ? PairingStatus::tryFrom($body['status'])
            : null;

        if ($status === null) {
            throw ServerRequestException::invalidPayload('polling pairing status');
        }

        return new PairingPollResultData(
            status: $status,
            token: is_string($body['token'] ?? null) ? $body['token'] : null,
            deviceName: is_string($body['device']['name'] ?? null) ? $body['device']['name'] : null,
        );
    }

    public function me(string $serverUrl, string $token): DeviceIdentityData
    {
        $response = $this->send(
            fn (): Response => $this->authenticatedRequest($serverUrl, $token)->get('/api/companion/me'),
            'checking device status',
        );

        $this->guardAuthResponse($response);

        if (! $response->successful()) {
            throw ServerRequestException::fromStatus($response->status(), 'checking device status');
        }

        $body = $response->json();

        if (! is_array($body) || ! is_array($body['device'] ?? null) || ! is_array($body['user'] ?? null)) {
            throw ServerRequestException::invalidPayload('checking device status');
        }

        return new DeviceIdentityData(
            deviceId: (int) ($body['device']['id'] ?? 0),
            deviceName: (string) ($body['device']['name'] ?? ''),
            platform: (string) ($body['device']['platform'] ?? ''),
            version: (string) ($body['device']['version'] ?? ''),
            userDisplayName: (string) ($body['user']['display_name'] ?? ''),
        );
    }

    /**
     * @param  list<DetectedAgentData>  $agents
     * @param  list<int>  $linkedProjectIds
     */
    public function heartbeat(
        string $serverUrl,
        string $token,
        string $version,
        array $agents,
        array $linkedProjectIds = [],
    ): HeartbeatResponseData {
        $agentPayloads = array_map(
            static fn (DetectedAgentData $agent): array => $agent->toPayload(),
            $agents,
        );

        $response = $this->send(
            fn (): Response => $this->authenticatedRequest($serverUrl, $token)->post('/api/companion/heartbeat', [
                'companion_version' => $version,
                'agents' => $agentPayloads,
                'linked_project_ids' => array_values($linkedProjectIds),
            ]),
            'sending heartbeat',
        );

        $this->guardAuthResponse($response);

        if (! $response->successful()) {
            throw ServerRequestException::fromStatus($response->status(), 'sending heartbeat');
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw ServerRequestException::invalidPayload('sending heartbeat');
        }

        return new HeartbeatResponseData(
            heartbeatInterval: max(1, (int) ($body['heartbeat_interval'] ?? self::DEFAULT_HEARTBEAT_INTERVAL_SECONDS)),
            jobs: $this->parseJobs($body['jobs'] ?? null),
        );
    }

    public function listJobs(string $serverUrl, string $token): JobsPollResponseData
    {
        $response = $this->send(
            fn (): Response => $this->authenticatedRequest($serverUrl, $token)->get('/api/companion/jobs'),
            'polling pending jobs',
        );

        $this->guardAuthResponse($response);

        if (! $response->successful()) {
            throw ServerRequestException::fromStatus($response->status(), 'polling pending jobs');
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw ServerRequestException::invalidPayload('polling pending jobs');
        }

        return new JobsPollResponseData(
            pollInterval: max(1, (int) ($body['poll_interval'] ?? self::DEFAULT_JOBS_POLL_INTERVAL_SECONDS)),
            jobs: $this->parseJobs($body['jobs'] ?? null),
        );
    }

    public function claimJob(string $serverUrl, string $token, int $jobId): CompanionJobData
    {
        $response = $this->send(
            fn (): Response => $this->authenticatedRequest($serverUrl, $token)->post("/api/companion/jobs/{$jobId}/claim"),
            "claiming job #{$jobId}",
        );

        $this->guardAuthResponse($response);

        if ($response->status() === 409) {
            throw JobConflictException::forJob($jobId);
        }

        if ($response->status() === 404) {
            throw JobNotFoundException::forJob($jobId);
        }

        if (! $response->successful()) {
            throw ServerRequestException::fromStatus($response->status(), "claiming job #{$jobId}");
        }

        $job = $this->parseJob($response->json('job'));

        if ($job === null) {
            throw ServerRequestException::invalidPayload("claiming job #{$jobId}");
        }

        return $job;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public function completeJob(string $serverUrl, string $token, int $jobId, array $result): void
    {
        $response = $this->send(
            fn (): Response => $this->authenticatedRequest($serverUrl, $token)->post("/api/companion/jobs/{$jobId}/complete", [
                'result' => $result,
            ]),
            "completing job #{$jobId}",
        );

        $this->guardAuthResponse($response);

        if (! $response->successful()) {
            throw ServerRequestException::fromStatus($response->status(), "completing job #{$jobId}");
        }
    }

    public function failJob(
        string $serverUrl,
        string $token,
        int $jobId,
        string $reason,
        ?string $errorCode = null,
    ): void {
        $payload = ['reason' => $reason];

        if ($errorCode !== null && $errorCode !== '') {
            $payload['error_code'] = $errorCode;
        }

        $response = $this->send(
            fn (): Response => $this->authenticatedRequest($serverUrl, $token)->post("/api/companion/jobs/{$jobId}/fail", $payload),
            "failing job #{$jobId}",
        );

        $this->guardAuthResponse($response);

        if (! $response->successful()) {
            throw ServerRequestException::fromStatus($response->status(), "failing job #{$jobId}");
        }
    }

    public function getRun(string $serverUrl, string $token, int $runId): AgentRunDetailData
    {
        $response = $this->send(
            fn (): Response => $this->authenticatedRequest($serverUrl, $token)->get("/api/companion/runs/{$runId}"),
            "fetching agent run #{$runId}",
        );

        $this->guardAuthResponse($response);

        if ($response->status() === 404) {
            throw JobNotFoundException::forJob($runId);
        }

        if (! $response->successful()) {
            throw ServerRequestException::fromStatus($response->status(), "fetching agent run #{$runId}");
        }

        $run = $response->json('run');

        if (! is_array($run)
            || ! isset($run['id'], $run['agent'], $run['project_id'], $run['branch_name'], $run['prompt'])
        ) {
            throw ServerRequestException::invalidPayload("fetching agent run #{$runId}");
        }

        return new AgentRunDetailData(
            id: (int) $run['id'],
            agent: (string) $run['agent'],
            status: (string) ($run['status'] ?? 'pending'),
            projectId: (int) $run['project_id'],
            branchName: (string) $run['branch_name'],
            prompt: (string) $run['prompt'],
        );
    }

    /**
     * @param  list<array{sequence: int, type: string, payload: array<string, mixed>}>  $events
     */
    public function appendRunEvents(string $serverUrl, string $token, int $runId, array $events): void
    {
        $response = $this->send(
            fn (): Response => $this->authenticatedRequest($serverUrl, $token)->post("/api/companion/runs/{$runId}/events", [
                'events' => $events,
            ]),
            "appending events for run #{$runId}",
        );

        $this->guardAuthResponse($response);

        if (! $response->successful()) {
            throw ServerRequestException::fromStatus($response->status(), "appending events for run #{$runId}");
        }
    }

    /**
     * @param  list<array{optionId: string, name: string, kind: string}>  $options
     */
    public function reportRunPermission(
        string $serverUrl,
        string $token,
        int $runId,
        string $acpRequestId,
        string $title,
        string $kind,
        array $options,
    ): int {
        return $this->reportPermission(
            $serverUrl,
            $token,
            "/api/companion/runs/{$runId}/permissions",
            "reporting permission for run #{$runId}",
            $acpRequestId,
            $title,
            $kind,
            $options,
        );
    }

    public function fetchRunDecisions(string $serverUrl, string $token, int $runId): RunDecisionsData
    {
        return $this->fetchDecisions(
            $serverUrl,
            $token,
            "/api/companion/runs/{$runId}/permissions/decisions",
            "polling decisions for run #{$runId}",
        );
    }

    public function markRunWaiting(string $serverUrl, string $token, int $runId): RunWaitingData
    {
        $context = "marking run #{$runId} waiting";

        $response = $this->send(
            fn (): Response => $this->authenticatedRequest($serverUrl, $token)->post("/api/companion/runs/{$runId}/waiting"),
            $context,
        );

        $this->guardAuthResponse($response);

        if (! $response->successful()) {
            throw ServerRequestException::fromStatus($response->status(), $context);
        }

        $run = $response->json('run');

        if (! is_array($run) || ! isset($run['id'], $run['status']) || ! is_string($run['status'])) {
            throw ServerRequestException::invalidPayload($context);
        }

        return new RunWaitingData(
            id: (int) $run['id'],
            status: $run['status'],
            waitingSince: is_string($run['waiting_since'] ?? null) ? $run['waiting_since'] : null,
        );
    }

    public function fetchRunReplies(string $serverUrl, string $token, int $runId): RunRepliesData
    {
        $context = "fetching replies for run #{$runId}";

        $response = $this->send(
            fn (): Response => $this->authenticatedRequest($serverUrl, $token)->get("/api/companion/runs/{$runId}/replies"),
            $context,
        );

        $this->guardAuthResponse($response);

        if (! $response->successful()) {
            throw ServerRequestException::fromStatus($response->status(), $context);
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw ServerRequestException::invalidPayload($context);
        }

        $replies = [];
        $rawReplies = is_array($body['replies'] ?? null) ? $body['replies'] : [];

        foreach ($rawReplies as $raw) {
            if (! is_array($raw) || ! isset($raw['id'], $raw['body']) || ! is_string($raw['body'])) {
                continue;
            }

            $rawModeId = $raw['mode_id'] ?? null;

            $replies[] = new RunReplyData(
                id: (int) $raw['id'],
                body: $raw['body'],
                createdAt: is_string($raw['created_at'] ?? null) ? $raw['created_at'] : null,
                modeId: is_string($rawModeId) && trim($rawModeId) !== '' ? trim($rawModeId) : null,
            );
        }

        return new RunRepliesData(
            cancelRequested: (bool) ($body['cancel_requested'] ?? false),
            replies: $replies,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function finishRun(string $serverUrl, string $token, int $runId, array $payload): void
    {
        $response = $this->send(
            fn (): Response => $this->authenticatedRequest($serverUrl, $token)->post("/api/companion/runs/{$runId}/finish", $payload),
            "finishing agent run #{$runId}",
        );

        $this->guardAuthResponse($response);

        if (! $response->successful()) {
            throw ServerRequestException::fromStatus($response->status(), "finishing agent run #{$runId}");
        }
    }

    public function getAsk(string $serverUrl, string $token, int $messageId): CompanionAskDetailData
    {
        $response = $this->send(
            fn (): Response => $this->authenticatedRequest($serverUrl, $token)->get("/api/companion/asks/{$messageId}"),
            "fetching ask #{$messageId}",
        );

        $this->guardAuthResponse($response);

        if ($response->status() === 404) {
            throw JobNotFoundException::forJob($messageId);
        }

        if (! $response->successful()) {
            throw ServerRequestException::fromStatus($response->status(), "fetching ask #{$messageId}");
        }

        $ask = $response->json('ask');

        if (! is_array($ask)
            || ! isset($ask['id'], $ask['project_id'], $ask['project_context'], $ask['question'])
        ) {
            throw ServerRequestException::invalidPayload("fetching ask #{$messageId}");
        }

        $history = [];
        foreach (is_array($ask['history'] ?? null) ? $ask['history'] : [] as $turn) {
            if (! is_array($turn) || ! is_string($turn['role'] ?? null) || ! is_string($turn['content'] ?? null)) {
                continue;
            }

            $history[] = [
                'role' => $turn['role'],
                'content' => $turn['content'],
            ];
        }

        $previousAssistantMessageId = $ask['previous_assistant_message_id'] ?? null;
        $taskId = $ask['task_id'] ?? null;

        $planSteps = [];
        foreach (is_array($ask['plan_steps'] ?? null) ? $ask['plan_steps'] : [] as $step) {
            if (is_string($step) && trim($step) !== '') {
                $planSteps[] = trim($step);
            }
        }

        return new CompanionAskDetailData(
            id: (int) $ask['id'],
            conversationId: (int) ($ask['ai_conversation_id'] ?? 0),
            projectId: (int) $ask['project_id'],
            status: (string) ($ask['status'] ?? 'pending'),
            projectContext: (string) $ask['project_context'],
            history: $history,
            question: (string) $ask['question'],
            previousAssistantMessageId: is_numeric($previousAssistantMessageId) && (int) $previousAssistantMessageId > 0
                ? (int) $previousAssistantMessageId
                : null,
            taskId: is_numeric($taskId) && (int) $taskId > 0 ? (int) $taskId : null,
            planSteps: $planSteps,
        );
    }

    /**
     * @param  list<array{sequence: int, text: string}>  $chunks
     */
    public function appendAskChunks(string $serverUrl, string $token, int $messageId, array $chunks): AppendAskChunksResultData
    {
        $response = $this->send(
            fn (): Response => $this->authenticatedRequest($serverUrl, $token)->post("/api/companion/asks/{$messageId}/chunks", [
                'chunks' => $chunks,
            ]),
            "appending chunks for ask #{$messageId}",
        );

        $this->guardAuthResponse($response);

        if (! $response->successful()) {
            throw ServerRequestException::fromStatus($response->status(), "appending chunks for ask #{$messageId}");
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw ServerRequestException::invalidPayload("appending chunks for ask #{$messageId}");
        }

        return new AppendAskChunksResultData(
            appended: (int) ($body['appended'] ?? 0),
            lastSequence: (int) ($body['last_sequence'] ?? 0),
            messageStatus: (string) ($body['message_status'] ?? 'pending'),
            cancelRequested: (bool) ($body['cancel_requested'] ?? false),
        );
    }

    /**
     * @param  list<array{optionId: string, name: string, kind: string}>  $options
     */
    public function reportAskPermission(
        string $serverUrl,
        string $token,
        int $messageId,
        string $acpRequestId,
        string $title,
        string $kind,
        array $options,
    ): int {
        return $this->reportPermission(
            $serverUrl,
            $token,
            "/api/companion/asks/{$messageId}/permissions",
            "reporting permission for ask #{$messageId}",
            $acpRequestId,
            $title,
            $kind,
            $options,
        );
    }

    public function fetchAskDecisions(string $serverUrl, string $token, int $messageId): RunDecisionsData
    {
        return $this->fetchDecisions(
            $serverUrl,
            $token,
            "/api/companion/asks/{$messageId}/permissions/decisions",
            "polling decisions for ask #{$messageId}",
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function finishAsk(string $serverUrl, string $token, int $messageId, array $payload): void
    {
        $response = $this->send(
            fn (): Response => $this->authenticatedRequest($serverUrl, $token)->post("/api/companion/asks/{$messageId}/finish", $payload),
            "finishing ask #{$messageId}",
        );

        $this->guardAuthResponse($response);

        if (! $response->successful()) {
            throw ServerRequestException::fromStatus($response->status(), "finishing ask #{$messageId}");
        }
    }

    /**
     * @param  array{status: string, content?: string, sources?: list<int>, failure_reason?: string}  $payload
     * @return string The run brief status Keystone reports after the finish.
     */
    public function finishRunBriefDraft(string $serverUrl, string $token, int $runBriefId, array $payload): string
    {
        $response = $this->send(
            fn (): Response => $this->authenticatedRequest($serverUrl, $token)->post("/api/companion/run-briefs/{$runBriefId}/finish", $payload),
            "finishing run brief #{$runBriefId}",
        );

        $this->guardAuthResponse($response);

        if (! $response->successful()) {
            throw ServerRequestException::fromStatus($response->status(), "finishing run brief #{$runBriefId}");
        }

        return (string) $response->json('run_brief.status');
    }

    /**
     * @param  list<array{optionId: string, name: string, kind: string}>  $options
     */
    private function reportPermission(
        string $serverUrl,
        string $token,
        string $path,
        string $context,
        string $acpRequestId,
        string $title,
        string $kind,
        array $options,
    ): int {
        $response = $this->send(
            fn (): Response => $this->authenticatedRequest($serverUrl, $token)->post($path, [
                'acp_request_id' => $acpRequestId,
                'title' => $title,
                'kind' => $kind,
                'options' => $options,
            ]),
            $context,
        );

        $this->guardAuthResponse($response);

        if (! $response->successful()) {
            throw ServerRequestException::fromStatus($response->status(), $context);
        }

        $permissionId = $response->json('permission.id');

        if (! is_numeric($permissionId)) {
            throw ServerRequestException::invalidPayload($context);
        }

        return (int) $permissionId;
    }

    private function fetchDecisions(
        string $serverUrl,
        string $token,
        string $path,
        string $context,
    ): RunDecisionsData {
        $response = $this->send(
            fn (): Response => $this->authenticatedRequest($serverUrl, $token)->get($path),
            $context,
        );

        $this->guardAuthResponse($response);

        if (! $response->successful()) {
            throw ServerRequestException::fromStatus($response->status(), $context);
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw ServerRequestException::invalidPayload($context);
        }

        $decisions = [];
        $rawDecisions = is_array($body['decisions'] ?? null) ? $body['decisions'] : [];

        foreach ($rawDecisions as $raw) {
            if (! is_array($raw) || ! isset($raw['id'], $raw['acp_request_id'], $raw['status'])) {
                continue;
            }

            $decisions[] = new RunPermissionDecisionData(
                id: (int) $raw['id'],
                acpRequestId: (string) $raw['acp_request_id'],
                status: (string) $raw['status'],
                chosenOptionId: is_string($raw['chosen_option_id'] ?? null) ? $raw['chosen_option_id'] : null,
            );
        }

        return new RunDecisionsData(
            cancelRequested: (bool) ($body['cancel_requested'] ?? false),
            decisions: $decisions,
        );
    }

    /**
     * @return list<CompanionJobData>
     */
    private function parseJobs(mixed $rawJobs): array
    {
        if (! is_array($rawJobs)) {
            return [];
        }

        $jobs = [];

        foreach ($rawJobs as $rawJob) {
            $job = $this->parseJob($rawJob);

            if ($job !== null) {
                $jobs[] = $job;
            }
        }

        return $jobs;
    }

    private function parseJob(mixed $rawJob): ?CompanionJobData
    {
        if (! is_array($rawJob) || ! isset($rawJob['id'], $rawJob['type'])) {
            return null;
        }

        $createdAt = is_string($rawJob['created_at'] ?? null) && trim($rawJob['created_at']) !== ''
            ? trim($rawJob['created_at'])
            : null;

        return new CompanionJobData(
            id: (int) $rawJob['id'],
            type: (string) $rawJob['type'],
            payload: is_array($rawJob['payload'] ?? null) ? $rawJob['payload'] : [],
            createdAt: $createdAt,
        );
    }

    private function baseRequest(string $serverUrl): PendingRequest
    {
        return $this->http
            ->baseUrl(rtrim($serverUrl, '/'))
            ->acceptJson()
            ->asJson()
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->timeout(self::REQUEST_TIMEOUT_SECONDS);
    }

    private function authenticatedRequest(string $serverUrl, string $token): PendingRequest
    {
        return $this->baseRequest($serverUrl)->withToken($token);
    }

    /**
     * @param  callable(): Response  $callback
     */
    private function send(callable $callback, string $context): Response
    {
        try {
            return $callback();
        } catch (ConnectionException $exception) {
            throw ServerRequestException::fromTransport($context, $exception->getMessage());
        }
    }

    private function guardAuthResponse(Response $response): void
    {
        if ($response->status() === 401) {
            throw UnauthorizedDeviceException::make();
        }
    }
}
