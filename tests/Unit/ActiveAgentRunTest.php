<?php

use App\Contracts\Clock;
use App\Data\RunRepliesData;
use App\Data\RunReplyData;
use App\Enums\AgentKind;
use App\Exceptions\ServerRequestException;
use App\Services\Acp\AcpClient;
use App\Services\Acp\AcpPumpResultData;
use App\Services\Acp\AgentEventMapper;
use App\Services\ActiveAgentRun;
use App\Services\GitRepository;
use App\Services\KeystoneClient;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('handles a permission request arriving while waiting using the existing permission flow', function (): void {
    $clock = new class implements Clock
    {
        public CarbonImmutable $current;

        public function __construct()
        {
            $this->current = CarbonImmutable::parse('2026-12-13 18:00:00');
        }

        public function now(): CarbonImmutable
        {
            return $this->current;
        }
    };

    $acp = new class extends AcpClient
    {
        /** @var list<AcpPumpResultData> */
        public array $queuedPumps = [];

        /** @var list<array{id: int|string, result: array<string, mixed>}> */
        public array $sentResponses = [];

        public bool $running = true;

        private int $nextId = 2;

        public function pump(): AcpPumpResultData
        {
            return array_shift($this->queuedPumps) ?? new AcpPumpResultData([], [], [], $this->running, null);
        }

        public function isRunning(): bool
        {
            return $this->running;
        }

        public function stop(): void
        {
            $this->running = false;
        }

        public function sendRequest(string $method, array $params): int
        {
            return $this->nextId++;
        }

        public function sendNotification(string $method, array $params): void {}

        public function sendResponse(int|string $id, array $result): void
        {
            $this->sentResponses[] = ['id' => $id, 'result' => $result];
        }
    };

    Http::fake([
        'https://keystone.test/api/companion/runs/501/waiting' => Http::response([
            'run' => ['id' => 501, 'status' => 'waiting_for_user', 'waiting_since' => '2026-12-13T18:00:00+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/501/permissions' => Http::response([
            'permission' => ['id' => 88, 'acp_request_id' => 'wait-perm-1', 'status' => 'pending'],
        ], 201),
        'https://keystone.test/api/companion/runs/501/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [[
                'id' => 88,
                'acp_request_id' => 'wait-perm-1',
                'status' => 'allowed',
                'chosen_option_id' => 'allow-once',
            ]],
        ], 200),
    ]);

    $run = new ActiveAgentRun(
        runId: 501,
        jobId: 601,
        branchName: 'keystone/run-501',
        worktreeDir: sys_get_temp_dir(),
        baseCommit: 'abc123',
        prompt: 'Start',
        acp: $acp,
        eventMapper: app(AgentEventMapper::class),
        client: app(KeystoneClient::class),
        git: app(GitRepository::class),
        clock: $clock,
        initialRequestId: 1,
    );

    // Advance lifecycle through initialize -> session/new -> session/set_mode -> session/prompt -> end_turn.
    $acp->queuedPumps = [
        new AcpPumpResultData([['jsonrpc' => '2.0', 'id' => 1, 'result' => ['protocolVersion' => 1]]], [], [], true, null),
        new AcpPumpResultData([['jsonrpc' => '2.0', 'id' => 2, 'result' => ['sessionId' => 'sess-501']]], [], [], true, null),
        new AcpPumpResultData([['jsonrpc' => '2.0', 'id' => 3, 'result' => []]], [], [], true, null),
        new AcpPumpResultData([['jsonrpc' => '2.0', 'id' => 4, 'result' => ['stopReason' => 'end_turn']]], [], [], true, null),
    ];

    for ($i = 0; $i < 4; $i++) {
        $run->pump('https://keystone.test', 'kc_token');
    }

    expect($run->isFinished())->toBeFalse()
        ->and($run->hasPendingPermissions())->toBeFalse();

    // A permission request arrives while waiting.
    $acp->queuedPumps[] = new AcpPumpResultData(
        responses: [],
        notifications: [],
        requests: [[
            'jsonrpc' => '2.0',
            'id' => 'wait-perm-1',
            'method' => 'session/request_permission',
            'params' => [
                'sessionId' => 'sess-501',
                'toolCall' => ['title' => 'Run check', 'kind' => 'execute'],
                'options' => [
                    ['optionId' => 'allow-once', 'name' => 'Allow once', 'kind' => 'allow_once'],
                    ['optionId' => 'deny', 'name' => 'Deny', 'kind' => 'reject_once'],
                ],
            ],
        ]],
        running: true,
        exitCode: null,
    );

    $run->pump('https://keystone.test', 'kc_token');

    expect($run->hasPendingPermissions())->toBeTrue();

    $run->pollDecisionsAndTimeouts('https://keystone.test', 'kc_token');

    expect($run->hasPendingPermissions())->toBeFalse()
        ->and($acp->sentResponses)->toBe([[
            'id' => 'wait-perm-1',
            'result' => [
                'outcome' => [
                    'outcome' => 'selected',
                    'optionId' => 'allow-once',
                ],
            ],
        ]]);

    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/runs/501/permissions');
    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/runs/501/permissions/decisions');
});

it('parses replies and distinguishes transient vs closed errors in KeystoneClient::fetchRunReplies', function (): void {
    Http::fake([
        'https://keystone.test/api/companion/runs/55/replies' => Http::sequence()
            ->push([
                'cancel_requested' => false,
                'replies' => [
                    ['id' => 9, 'body' => 'Reply body', 'created_at' => '2026-12-13T18:05:00+00:00'],
                ],
            ], 200)
            ->push(['message' => 'Too many requests'], 429)
            ->push(['message' => 'Already finished'], 409),
    ]);

    $client = app(KeystoneClient::class);
    $result = $client->fetchRunReplies('https://keystone.test', 'kc_token', 55);

    expect($result)->toBeInstanceOf(RunRepliesData::class)
        ->and($result->cancelRequested)->toBeFalse()
        ->and($result->replies)->toHaveCount(1)
        ->and($result->replies[0])->toBeInstanceOf(RunReplyData::class)
        ->and($result->replies[0]->id)->toBe(9)
        ->and($result->replies[0]->body)->toBe('Reply body')
        ->and($result->replies[0]->createdAt)->toBe('2026-12-13T18:05:00+00:00');

    try {
        $client->fetchRunReplies('https://keystone.test', 'kc_token', 55);
        test()->fail('Expected transient ServerRequestException for 429.');
    } catch (ServerRequestException $exception) {
        expect($exception->isTransient())->toBeTrue()
            ->and($exception->statusCode())->toBe(429);
    }

    try {
        $client->fetchRunReplies('https://keystone.test', 'kc_token', 55);
        test()->fail('Expected non-transient ServerRequestException for 409.');
    } catch (ServerRequestException $exception) {
        expect($exception->isTransient())->toBeFalse()
            ->and($exception->statusCode())->toBe(409);
    }
});

it('returns a dropped summary and skips job sync when finishRun returns 404 or 409', function (int $statusCode): void {
    $clock = new class implements Clock
    {
        public function now(): CarbonImmutable
        {
            return CarbonImmutable::parse('2026-12-14 16:00:00');
        }
    };

    $acp = new class extends AcpClient
    {
        /** @var list<AcpPumpResultData> */
        public array $queuedPumps = [];

        public bool $running = true;

        private int $nextId = 2;

        public function pump(): AcpPumpResultData
        {
            return array_shift($this->queuedPumps) ?? new AcpPumpResultData([], [], [], $this->running, null);
        }

        public function isRunning(): bool
        {
            return $this->running;
        }

        public function stop(): void
        {
            $this->running = false;
        }

        public function sendRequest(string $method, array $params): int
        {
            return $this->nextId++;
        }

        public function sendNotification(string $method, array $params): void {}

        public function sendResponse(int|string $id, array $result): void {}
    };

    Http::fake([
        'https://keystone.test/api/companion/runs/502/waiting' => Http::response([
            'run' => ['id' => 502, 'status' => 'waiting_for_user', 'waiting_since' => '2026-12-14T16:00:00+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/502/finish' => Http::response([
            'message' => 'Closed on server.',
        ], $statusCode),
    ]);

    $run = new ActiveAgentRun(
        runId: 502,
        jobId: 602,
        branchName: 'keystone/run-502',
        worktreeDir: sys_get_temp_dir(),
        baseCommit: 'abc123',
        prompt: 'Start',
        acp: $acp,
        eventMapper: app(AgentEventMapper::class),
        client: app(KeystoneClient::class),
        git: app(GitRepository::class),
        clock: $clock,
        initialRequestId: 1,
    );

    $acp->queuedPumps = [
        new AcpPumpResultData([['jsonrpc' => '2.0', 'id' => 1, 'result' => ['protocolVersion' => 1]]], [], [], true, null),
        new AcpPumpResultData([['jsonrpc' => '2.0', 'id' => 2, 'result' => ['sessionId' => 'sess-502']]], [], [], true, null),
        new AcpPumpResultData([['jsonrpc' => '2.0', 'id' => 3, 'result' => []]], [], [], true, null),
        new AcpPumpResultData([['jsonrpc' => '2.0', 'id' => 4, 'result' => ['stopReason' => 'end_turn']]], [], [], true, null),
        new AcpPumpResultData([], [], [], false, 0),
    ];

    for ($i = 0; $i < 5; $i++) {
        $run->pump('https://keystone.test', 'kc_token');
    }

    expect($run->isFinished())->toBeTrue()
        ->and($run->isDroppedByServer())->toBeFalse();

    $summary = $run->finishAndReport('https://keystone.test', 'kc_token');

    expect($run->isDroppedByServer())->toBeTrue()
        ->and($summary['status'])->toBe('dropped')
        ->and($summary['dropped'])->toBeTrue();

    Http::assertNotSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/jobs/602/complete');
    Http::assertNotSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/jobs/602/fail');
})->with([404, 409]);

it('still sets mode accept-edits for an Antigravity run (regression)', function (): void {
    $clock = new class implements Clock
    {
        public function now(): CarbonImmutable
        {
            return CarbonImmutable::parse('2026-12-14 20:00:00');
        }
    };

    $acp = new class extends AcpClient
    {
        /** @var list<AcpPumpResultData> */
        public array $queuedPumps = [];

        /** @var list<array{method: string, params: array<string, mixed>}> */
        public array $sentRequests = [];

        public bool $running = true;

        private int $nextId = 2;

        public function pump(): AcpPumpResultData
        {
            return array_shift($this->queuedPumps) ?? new AcpPumpResultData([], [], [], $this->running, null);
        }

        public function isRunning(): bool
        {
            return $this->running;
        }

        public function stop(): void
        {
            $this->running = false;
        }

        public function sendRequest(string $method, array $params): int
        {
            $this->sentRequests[] = ['method' => $method, 'params' => $params];

            return $this->nextId++;
        }

        public function sendNotification(string $method, array $params): void {}

        public function sendResponse(int|string $id, array $result): void {}
    };

    $run = new ActiveAgentRun(
        runId: 503,
        jobId: 603,
        branchName: 'keystone/run-503',
        worktreeDir: sys_get_temp_dir(),
        baseCommit: 'abc123',
        prompt: 'Start',
        acp: $acp,
        eventMapper: app(AgentEventMapper::class),
        client: app(KeystoneClient::class),
        git: app(GitRepository::class),
        clock: $clock,
        initialRequestId: 1,
        agentKind: AgentKind::Antigravity,
    );

    $acp->queuedPumps = [
        new AcpPumpResultData([['jsonrpc' => '2.0', 'id' => 1, 'result' => ['protocolVersion' => 1]]], [], [], true, null),
        new AcpPumpResultData([['jsonrpc' => '2.0', 'id' => 2, 'result' => ['sessionId' => 'sess-503']]], [], [], true, null),
    ];

    $run->pump('https://keystone.test', 'kc_token');
    $run->pump('https://keystone.test', 'kc_token');

    expect(AgentKind::Antigravity->runStartModeId())->toBe('accept-edits')
        ->and($acp->sentRequests[1])->toBe([
            'method' => 'session/set_mode',
            'params' => ['sessionId' => 'sess-503', 'modeId' => 'accept-edits'],
        ]);
});

it('still sets accept-edits for Claude Code runs and default for Claude Code ask (regression)', function (): void {
    $clock = new class implements Clock
    {
        public function now(): CarbonImmutable
        {
            return CarbonImmutable::parse('2026-12-14 20:00:00');
        }
    };

    $acp = new class extends AcpClient
    {
        /** @var list<AcpPumpResultData> */
        public array $queuedPumps = [];

        /** @var list<array{method: string, params: array<string, mixed>}> */
        public array $sentRequests = [];

        public bool $running = true;

        private int $nextId = 2;

        public function pump(): AcpPumpResultData
        {
            return array_shift($this->queuedPumps) ?? new AcpPumpResultData([], [], [], $this->running, null);
        }

        public function isRunning(): bool
        {
            return $this->running;
        }

        public function stop(): void
        {
            $this->running = false;
        }

        public function sendRequest(string $method, array $params): int
        {
            $this->sentRequests[] = ['method' => $method, 'params' => $params];

            return $this->nextId++;
        }

        public function sendNotification(string $method, array $params): void {}

        public function sendResponse(int|string $id, array $result): void {}
    };

    $run = new ActiveAgentRun(
        runId: 504,
        jobId: 604,
        branchName: 'keystone/run-504',
        worktreeDir: sys_get_temp_dir(),
        baseCommit: 'abc123',
        prompt: 'Start',
        acp: $acp,
        eventMapper: app(AgentEventMapper::class),
        client: app(KeystoneClient::class),
        git: app(GitRepository::class),
        clock: $clock,
        initialRequestId: 1,
        agentKind: AgentKind::ClaudeCode,
    );

    $acp->queuedPumps = [
        new AcpPumpResultData([['jsonrpc' => '2.0', 'id' => 1, 'result' => ['protocolVersion' => 1]]], [], [], true, null),
        new AcpPumpResultData([['jsonrpc' => '2.0', 'id' => 2, 'result' => ['sessionId' => 'sess-504']]], [], [], true, null),
    ];

    $run->pump('https://keystone.test', 'kc_token');
    $run->pump('https://keystone.test', 'kc_token');

    expect(AgentKind::ClaudeCode->runStartModeId())->toBe('accept-edits')
        ->and(AgentKind::ClaudeCode->requiredModeId())->toBe('default')
        ->and($acp->sentRequests[1])->toBe([
            'method' => 'session/set_mode',
            'params' => ['sessionId' => 'sess-504', 'modeId' => 'accept-edits'],
        ]);
});

it('sends session/set_mode build before the follow-up prompt and waits for its response before sending session/prompt', function (): void {
    $clock = new class implements Clock
    {
        public CarbonImmutable $current;

        public function __construct()
        {
            $this->current = CarbonImmutable::parse('2026-12-14 20:00:00');
        }

        public function now(): CarbonImmutable
        {
            return $this->current;
        }
    };

    $acp = new class extends AcpClient
    {
        /** @var list<AcpPumpResultData> */
        public array $queuedPumps = [];

        /** @var list<array{id: int, method: string, params: array<string, mixed>}> */
        public array $sentRequests = [];

        public bool $running = true;

        private int $nextId = 2;

        public function pump(): AcpPumpResultData
        {
            return array_shift($this->queuedPumps) ?? new AcpPumpResultData([], [], [], $this->running, null);
        }

        public function isRunning(): bool
        {
            return $this->running;
        }

        public function stop(): void
        {
            $this->running = false;
        }

        public function sendRequest(string $method, array $params): int
        {
            $id = $this->nextId++;
            $this->sentRequests[] = ['id' => $id, 'method' => $method, 'params' => $params];

            return $id;
        }

        public function sendNotification(string $method, array $params): void {}

        public function sendResponse(int|string $id, array $result): void {}
    };

    Http::fake([
        'https://keystone.test/api/companion/runs/505/waiting' => Http::response([
            'run' => ['id' => 505, 'status' => 'waiting_for_user', 'waiting_since' => '2026-12-14T20:00:00+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/505/replies' => Http::response([
            'cancel_requested' => false,
            'replies' => [
                ['id' => 77, 'body' => 'Execute the plan', 'mode_id' => 'build', 'created_at' => '2026-12-14T20:00:01+00:00'],
            ],
        ], 200),
    ]);

    $run = new ActiveAgentRun(
        runId: 505,
        jobId: 605,
        branchName: 'keystone/run-505',
        worktreeDir: sys_get_temp_dir(),
        baseCommit: 'abc123',
        prompt: 'Plan first',
        acp: $acp,
        eventMapper: app(AgentEventMapper::class),
        client: app(KeystoneClient::class),
        git: app(GitRepository::class),
        clock: $clock,
        initialRequestId: 1,
        agentKind: AgentKind::OpenCode,
    );

    $acp->queuedPumps = [
        new AcpPumpResultData([['jsonrpc' => '2.0', 'id' => 1, 'result' => ['protocolVersion' => 1]]], [], [], true, null),
        new AcpPumpResultData([['jsonrpc' => '2.0', 'id' => 2, 'result' => ['sessionId' => 'sess-505']]], [], [], true, null),
        new AcpPumpResultData([['jsonrpc' => '2.0', 'id' => 3, 'result' => []]], [], [], true, null),
        new AcpPumpResultData([['jsonrpc' => '2.0', 'id' => 4, 'result' => ['stopReason' => 'end_turn']]], [], [], true, null),
    ];

    for ($i = 0; $i < 4; $i++) {
        $run->pump('https://keystone.test', 'kc_token');
    }

    expect($acp->sentRequests)->toHaveCount(3)
        ->and($acp->sentRequests[1])->toBe(['id' => 3, 'method' => 'session/set_mode', 'params' => ['sessionId' => 'sess-505', 'modeId' => 'plan']]);

    $run->pollReplies('https://keystone.test', 'kc_token');

    // session/set_mode build was sent (id 5), and session/prompt MUST NOT be sent yet.
    expect($acp->sentRequests)->toHaveCount(4)
        ->and($acp->sentRequests[3])->toBe([
            'id' => 5,
            'method' => 'session/set_mode',
            'params' => ['sessionId' => 'sess-505', 'modeId' => 'build'],
        ]);

    // Pumping without a set_mode response must keep waiting for set_mode and not send prompt or re-poll replies.
    $clock->current = $clock->current->addSeconds(5);
    $run->pump('https://keystone.test', 'kc_token');
    $run->pollReplies('https://keystone.test', 'kc_token');
    expect($acp->sentRequests)->toHaveCount(4);

    // Only after session/set_mode responds is session/prompt sent.
    $acp->queuedPumps[] = new AcpPumpResultData([['jsonrpc' => '2.0', 'id' => 5, 'result' => []]], [], [], true, null);
    $run->pump('https://keystone.test', 'kc_token');

    expect($acp->sentRequests)->toHaveCount(5)
        ->and($acp->sentRequests[4])->toBe([
            'id' => 6,
            'method' => 'session/prompt',
            'params' => [
                'sessionId' => 'sess-505',
                'prompt' => [['type' => 'text', 'text' => 'Execute the plan']],
            ],
        ]);
});

it('parses nullable mode_id and sends only session/prompt when a reply has no mode_id (regression)', function (): void {
    Http::fake([
        'https://keystone.test/api/companion/runs/56/replies' => Http::response([
            'cancel_requested' => false,
            'replies' => [
                ['id' => 11, 'body' => 'Without key', 'created_at' => '2026-12-14T20:05:00+00:00'],
                ['id' => 12, 'body' => 'Explicit null', 'mode_id' => null, 'created_at' => '2026-12-14T20:06:00+00:00'],
            ],
        ], 200),
    ]);

    $parsed = app(KeystoneClient::class)->fetchRunReplies('https://keystone.test', 'kc_token', 56);

    expect($parsed->replies)->toHaveCount(2)
        ->and($parsed->replies[0]->modeId)->toBeNull()
        ->and($parsed->replies[1]->modeId)->toBeNull();
});
