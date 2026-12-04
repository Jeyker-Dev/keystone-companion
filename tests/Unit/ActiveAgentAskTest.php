<?php

use App\Contracts\Clock;
use App\Services\Acp\AcpClient;
use App\Services\Acp\AcpPumpResultData;
use App\Services\Acp\AcpSessionLifecycle;
use App\Services\Acp\AgentEventMapper;
use App\Services\ActiveAgentAsk;
use App\Services\KeystoneClient;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function makeUnitTestAsk(AcpClient $acp, Clock $clock): ActiveAgentAsk
{
    return new ActiveAgentAsk(
        messageId: 700,
        jobId: 800,
        projectId: 7,
        repoPath: sys_get_temp_dir(),
        prompt: 'Explain the architecture',
        acp: $acp,
        eventMapper: app(AgentEventMapper::class),
        client: app(KeystoneClient::class),
        clock: $clock,
        initialRequestId: 1,
        conversationId: 12,
        existingSessionId: 'sess-unit-1',
        initialPhase: AcpSessionLifecycle::PHASE_PROMPTING,
    );
}

it('reports hasQueuedChunks only when non-empty and active, preserves queue on transient errors, and final-flushes before finish', function (): void {
    $clock = new class implements Clock
    {
        public CarbonImmutable $current;

        public function __construct()
        {
            $this->current = CarbonImmutable::parse('2026-12-03 12:00:00');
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

        public bool $running = true;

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
            return 1;
        }

        public function sendNotification(string $method, array $params): void {}

        public function sendResponse(int|string $id, array $result): void {}
    };

    Http::fake([
        'https://keystone.test/api/companion/asks/700/chunks' => Http::sequence()
            ->push(['message' => 'Temporary 500'], 500)
            ->push(['appended' => 1, 'last_sequence' => 1, 'message_status' => 'pending'], 201)
            ->push(['message' => 'Temporary 500 on final'], 500)
            ->push(['appended' => 1, 'last_sequence' => 2, 'message_status' => 'pending'], 201),
        'https://keystone.test/api/companion/asks/700/finish' => Http::response([
            'message' => ['id' => 700, 'status' => 'completed'],
        ], 200),
    ]);

    $ask = makeUnitTestAsk($acp, $clock);

    // Initially empty: no chunk HTTP request when flushChunks() is called.
    expect($ask->hasQueuedChunks())->toBeFalse();
    $ask->flushChunks('https://keystone.test', 'kc_token');
    Http::assertNothingSent();

    // Enqueue one chunk via pump().
    $acp->queuedPumps[] = new AcpPumpResultData(
        responses: [],
        notifications: [[
            'jsonrpc' => '2.0',
            'method' => 'session/update',
            'params' => [
                'sessionId' => 'sess-unit-1',
                'update' => [
                    'sessionUpdate' => 'agent_message_chunk',
                    'content' => ['type' => 'text', 'text' => 'First part '],
                ],
            ],
        ]],
        requests: [],
        running: true,
        exitCode: null,
    );
    $ask->pump('https://keystone.test', 'kc_token');
    expect($ask->hasQueuedChunks())->toBeTrue();

    // First flush hits 500 transient error: chunk stays queued for retry.
    $ask->flushChunks('https://keystone.test', 'kc_token');
    expect($ask->hasQueuedChunks())->toBeTrue();

    // Second flush succeeds: queue becomes empty.
    $ask->flushChunks('https://keystone.test', 'kc_token');
    expect($ask->hasQueuedChunks())->toBeFalse();

    // Second chunk arrives together with prompt completion; finishAndReport retries transient 500 and sends before finish.
    $acp->queuedPumps[] = new AcpPumpResultData(
        responses: [[
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => ['stopReason' => 'end_turn', 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]],
        ]],
        notifications: [[
            'jsonrpc' => '2.0',
            'method' => 'session/update',
            'params' => [
                'sessionId' => 'sess-unit-1',
                'update' => [
                    'sessionUpdate' => 'agent_message_chunk',
                    'content' => ['type' => 'text', 'text' => 'Second part.'],
                ],
            ],
        ]],
        requests: [],
        running: true,
        exitCode: null,
    );
    $ask->pump('https://keystone.test', 'kc_token');
    expect($ask->isFinished())->toBeTrue()
        ->and($ask->hasQueuedChunks())->toBeTrue();

    $summary = $ask->finishAndReport('https://keystone.test', 'kc_token');
    expect($summary['status'])->toBe('completed')
        ->and($ask->hasQueuedChunks())->toBeFalse();

    $recorded = collect(Http::recorded())->map(fn (array $pair): Request => $pair[0])->values();
    $chunkUrls = $recorded->filter(fn (Request $r): bool => str_ends_with($r->url(), '/chunks'))->values();
    $finishIndex = $recorded->search(fn (Request $r): bool => str_ends_with($r->url(), '/finish'));

    expect($chunkUrls)->toHaveCount(4)
        ->and($finishIndex)->toBe(4)
        ->and($chunkUrls[1]['chunks'])->toBe([['sequence' => 1, 'text' => 'First part ']])
        ->and($chunkUrls[3]['chunks'])->toBe([['sequence' => 2, 'text' => 'Second part.']]);
});
