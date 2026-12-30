<?php

use App\Contracts\Clock;
use App\Contracts\Sleeper;
use App\Data\CompanionConfigData;
use App\Services\AgentDetector;
use App\Services\ConfigStore;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->configDir = createTempTestDir('keystone-companion-ask-cfg');
    $this->dataDir = createTempTestDir('keystone-companion-ask-data');
    $this->fakeBinDir = createTempTestDir('keystone-companion-ask-bin');
    $this->repoDir = createTempTestDir('keystone-companion-ask-repo');
    $this->logFile = $this->dataDir.'/acp-log.jsonl';

    (new Process(['git', 'init', '-b', 'main', $this->repoDir]))->mustRun();
    (new Process(['git', '-C', $this->repoDir, 'config', 'user.email', 'test@example.com']))->mustRun();
    (new Process(['git', '-C', $this->repoDir, 'config', 'user.name', 'Test User']))->mustRun();
    file_put_contents($this->repoDir.'/README.md', "# Demo\n");
    mkdir($this->repoDir.'/docs', 0755, true);
    file_put_contents($this->repoDir.'/docs/guide.md', "# Guide\n");
    (new Process(['git', '-C', $this->repoDir, 'add', '.']))->mustRun();
    (new Process(['git', '-C', $this->repoDir, 'commit', '-m', 'Initial commit']))->mustRun();

    $store = new ConfigStore($this->configDir, $this->dataDir);
    $store->save(new CompanionConfigData(
        server: 'https://keystone.test',
        token: 'kc_ask_device_token_12345',
        links: [7 => realpath($this->repoDir)],
    ));

    $this->app->instance(ConfigStore::class, $store);
    $this->app->instance(AgentDetector::class, new AgentDetector($this->fakeBinDir));

    $this->clock = new class implements Clock
    {
        public CarbonImmutable $current;

        public function __construct()
        {
            $this->current = CarbonImmutable::parse('2026-12-01 20:00:00');
        }

        public function now(): CarbonImmutable
        {
            return $this->current;
        }

        public function advanceMilliseconds(int $ms): void
        {
            $this->current = $this->current->addMilliseconds($ms);
        }

        public function advanceSeconds(int $seconds): void
        {
            $this->current = $this->current->addSeconds($seconds);
        }
    };
    $this->app->instance(Clock::class, $this->clock);

    $this->stepAdvanceSeconds = 2;
    $testCase = $this;

    $this->app->instance(Sleeper::class, new class($testCase) implements Sleeper
    {
        public function __construct(private readonly object $testCase) {}

        public function sleep(int $seconds, ?callable $shouldStop = null): void
        {
            $this->testCase->clock->advanceSeconds($seconds);
        }

        public function sleepMilliseconds(int $milliseconds, ?callable $shouldStop = null): void
        {
            usleep(15_000);
            if (is_callable($this->testCase->sleepMillisecondsCallback ?? null)) {
                ($this->testCase->sleepMillisecondsCallback)($milliseconds);

                return;
            }
            $advance = is_callable($this->testCase->advanceStepCallback ?? null)
                ? ($this->testCase->advanceStepCallback)()
                : $this->testCase->stepAdvanceSeconds;
            $this->testCase->clock->advanceSeconds($advance);
        }
    });

    $this->installAgy = function (string $scenario, array $extraEnv = [], string $binaryName = 'agy'): void {
        $fixture = realpath(__DIR__.'/../Fixtures/fake-acp-agent.php');
        $envPrefix = '';

        foreach ($extraEnv as $key => $value) {
            $envPrefix .= $key.'='.escapeshellarg((string) $value).' ';
        }

        $script = "#!/bin/sh\n"
            ."if [ \"\$1\" = \"--version\" ]; then\n"
            ."  echo 'antigravity-cli 1.5.20'\n"
            ."  exit 0\n"
            ."fi\n"
            .'FAKE_ACP_SCENARIO='.escapeshellarg($scenario).' '
            .'FAKE_ACP_LOG='.escapeshellarg($this->logFile).' '
            .$envPrefix
            .'exec '.escapeshellarg(PHP_BINARY).' '.escapeshellarg((string) $fixture)." \"\$@\"\n";

        $path = $this->fakeBinDir.'/'.$binaryName;
        file_put_contents($path, $script);
        chmod($path, 0755);
    };

    $this->readLog = function (): array {
        if (! is_file($this->logFile)) {
            return [];
        }

        $lines = file($this->logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $entries = array_map(static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR), $lines);

        $probePids = collect($entries)
            ->where('event', 'started')
            ->filter(fn (array $e): bool => str_contains((string) ($e['cwd'] ?? ''), 'keystone-model-probe-'))
            ->pluck('pid')
            ->all();

        return collect($entries)
            ->reject(fn (array $e): bool => in_array($e['pid'] ?? null, $probePids, true))
            ->values()
            ->all();
    };
});

afterEach(function (): void {
    removeTempTestDir($this->configDir ?? null);
    removeTempTestDir($this->dataDir ?? null);
    removeTempTestDir($this->fakeBinDir ?? null);
    removeTempTestDir($this->repoDir ?? null);
});

it('runs ask_agent in linked repo with plan mode, builds prompt with context+history+question, streams chunks without thoughts, reports files_read, and leaves git clean', function (): void {
    ($this->installAgy)('ask_success');
    $headBefore = trim((new Process(['git', '-C', $this->repoDir, 'rev-parse', 'HEAD']))->mustRun()->getOutput());

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 301, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 81], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/301/claim' => Http::response([
            'job' => ['id' => 301, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 81], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/81' => Http::response([
            'ask' => [
                'id' => 81,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'ADR-001: Keep companion stateless.',
                'history' => [
                    ['role' => 'user', 'content' => 'What stack is this?'],
                    ['role' => 'assistant', 'content' => 'Laravel Zero CLI.'],
                ],
                'question' => 'What does README.md say?',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/81/chunks' => Http::response([
            'appended' => 2,
            'last_sequence' => 2,
            'message_status' => 'pending',
        ], 201),
        'https://keystone.test/api/companion/asks/81/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/asks/81/finish' => Http::response([
            'message' => [
                'id' => 81,
                'status' => 'completed',
                'model' => 'Antigravity',
                'files_read' => ['README.md'],
            ],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $logEntries = ($this->readLog)();
    $started = collect($logEntries)->firstWhere('event', 'started');
    $received = collect($logEntries)->where('event', 'received')->pluck('message');

    expect($started['argv'])->toBe(['acp', '--disable-telemetry'])
        ->and(realpath($started['cwd']))->toBe(realpath($this->repoDir))
        ->and($received->pluck('method')->filter()->values()->all())->toBe([
            'initialize',
            'session/new',
            'session/set_mode',
            'session/prompt',
        ]);

    $setMode = $received->first(fn (array $m): bool => ($m['method'] ?? null) === 'session/set_mode');
    $prompt = $received->first(fn (array $m): bool => ($m['method'] ?? null) === 'session/prompt');
    $promptText = $prompt['params']['prompt'][0]['text'] ?? '';

    expect($setMode['params']['modeId'])->toBe('plan')
        ->and($promptText)->toContain('ADR-001: Keep companion stateless.')
        ->and($promptText)->toContain('What stack is this?')
        ->and($promptText)->toContain('Laravel Zero CLI.')
        ->and($promptText)->toContain('What does README.md say?');

    $chunkRequests = collect(Http::recorded())
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/81/chunks')
        ->values();

    expect($chunkRequests)->not->toBeEmpty();

    $allChunks = $chunkRequests->flatMap(fn (Request $r): array => $r['chunks'])->values()->all();
    $combinedText = implode('', array_column($allChunks, 'text'));

    expect($combinedText)->toBe('The README says Demo.')
        ->and($combinedText)->not->toContain('Secret internal thought')
        ->and(array_column($allChunks, 'sequence'))->toBe([1, 2]);

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/asks/81/finish'
            && $request['status'] === 'completed'
            && $request['usage'] === ['input_tokens' => 300, 'output_tokens' => 45]
            && $request['files_read'] === ['README.md']
            && ($request['tools_used']['files_read'] ?? null) === ['README.md'];
    });

    // No worktrees, branches, or git writes in the linked repository.
    expect(is_dir($this->dataDir.'/worktrees'))->toBeFalse();
    $gitStatus = trim((new Process(['git', '-C', $this->repoDir, 'status', '--porcelain']))->mustRun()->getOutput());
    $branches = trim((new Process(['git', '-C', $this->repoDir, 'branch', '--format=%(refname:short)']))->mustRun()->getOutput());
    $headAfter = trim((new Process(['git', '-C', $this->repoDir, 'rev-parse', 'HEAD']))->mustRun()->getOutput());

    expect($gitStatus)->toBe('')
        ->and($branches)->toBe('main')
        ->and($headAfter)->toBe($headBefore);
});

it('fails the ask when setting plan mode returns an error', function (): void {
    ($this->installAgy)('set_mode_error');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 302, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 82], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/302/claim' => Http::response([
            'job' => ['id' => 302, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 82], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/82' => Http::response([
            'ask' => [
                'id' => 82,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'Explain?',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/82/finish' => Http::response([
            'message' => ['id' => 82, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $methods = collect(($this->readLog)())
        ->where('event', 'received')
        ->pluck('message.method')
        ->filter()
        ->values()
        ->all();

    expect($methods)->toBe(['initialize', 'session/new', 'session/set_mode']);

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/asks/82/finish'
            && $request['status'] === 'failed'
            && str_contains((string) $request['failure_reason'], 'plan');
    });
});

it('relays session/request_permission for Ask, awaits decision, and replies with selected option while staying in plan mode', function (string $decisionStatus, string $optionId, string $permTitle): void {
    ($this->installAgy)('ask_permission', [
        'FAKE_ACP_PERMISSION_TITLE' => $permTitle,
    ]);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 303, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 83], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/303/claim' => Http::response([
            'job' => ['id' => 303, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 83], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/83' => Http::response([
            'ask' => [
                'id' => 83,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'Run tests?',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/83/permissions' => Http::response([
            'permission' => ['id' => 951, 'acp_request_id' => 'ask-perm-1', 'status' => 'pending'],
        ], 201),
        'https://keystone.test/api/companion/asks/83/permissions/decisions' => function () use ($decisionStatus, $optionId) {
            $permissionPosted = collect(Http::recorded())
                ->contains(fn (array $pair): bool => $pair[0]->url() === 'https://keystone.test/api/companion/asks/83/permissions');

            if (! $permissionPosted) {
                return Http::response(['cancel_requested' => false, 'decisions' => []], 200);
            }

            return Http::response([
                'cancel_requested' => false,
                'decisions' => [
                    [
                        'id' => 951,
                        'acp_request_id' => 'ask-perm-1',
                        'status' => $decisionStatus,
                        'chosen_option_id' => $optionId,
                    ],
                ],
            ], 200);
        },
        'https://keystone.test/api/companion/asks/83/chunks' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'message_status' => 'pending',
            'cancel_requested' => false,
        ], 201),
        'https://keystone.test/api/companion/asks/83/finish' => Http::response([
            'message' => ['id' => 83, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    Http::assertSent(function (Request $request) use ($permTitle): bool {
        return $request->url() === 'https://keystone.test/api/companion/asks/83/permissions'
            && $request['acp_request_id'] === 'ask-perm-1'
            && $request['title'] === $permTitle
            && $request['kind'] === 'execute'
            && count($request['options']) === 2;
    });

    $received = collect(($this->readLog)())->where('event', 'received')->pluck('message');
    $setMode = $received->first(fn (array $m): bool => ($m['method'] ?? null) === 'session/set_mode');
    $permResponses = $received
        ->filter(fn (array $m): bool => ! isset($m['method']) && ($m['id'] ?? null) === 'ask-perm-1')
        ->values();

    expect($setMode['params']['modeId'])->toBe('plan')
        ->and($permResponses)->toHaveCount(1)
        ->and($permResponses->first()['result']['outcome'])->toBe([
            'outcome' => 'selected',
            'optionId' => $optionId,
        ]);

    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/83/finish' && $r['status'] === 'completed');
})->with([
    'command allowed' => ['allowed', 'allow-cmd', 'Run shell command'],
    'command denied' => ['denied', 'reject-plan', 'Run shell command'],
    'mcp tool allowed' => ['allowed', 'allow-cmd', 'MCP Tool engram/mem_search'],
]);

it('replies with reject option when Ask permission decision is expired or when local 300s timeout elapses', function (bool $serverExpired): void {
    ($this->installAgy)('ask_permission');

    $this->advanceStepCallback = function () use ($serverExpired): int {
        if ($serverExpired) {
            return 2;
        }

        $permissionPosted = collect(Http::recorded())
            ->contains(fn (array $pair): bool => $pair[0]->url() === 'https://keystone.test/api/companion/asks/183/permissions');

        return $permissionPosted ? 120 : 2;
    };

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 312, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 183], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/312/claim' => Http::response([
            'job' => ['id' => 312, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 183], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/183' => Http::response([
            'ask' => [
                'id' => 183,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'Wait for timeout?',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/183/permissions' => Http::response([
            'permission' => ['id' => 952, 'acp_request_id' => 'ask-perm-1', 'status' => 'pending'],
        ], 201),
        'https://keystone.test/api/companion/asks/183/permissions/decisions' => function () use ($serverExpired) {
            $permissionPosted = collect(Http::recorded())
                ->contains(fn (array $pair): bool => $pair[0]->url() === 'https://keystone.test/api/companion/asks/183/permissions');

            if ($serverExpired && $permissionPosted) {
                return Http::response([
                    'cancel_requested' => false,
                    'decisions' => [
                        [
                            'id' => 952,
                            'acp_request_id' => 'ask-perm-1',
                            'status' => 'expired',
                            'chosen_option_id' => null,
                        ],
                    ],
                ], 200);
            }

            return Http::response(['cancel_requested' => false, 'decisions' => []], 200);
        },
        'https://keystone.test/api/companion/asks/183/chunks' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'message_status' => 'pending',
            'cancel_requested' => false,
        ], 201),
        'https://keystone.test/api/companion/asks/183/finish' => Http::response([
            'message' => ['id' => 183, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $permResponses = collect(($this->readLog)())
        ->where('event', 'received')
        ->pluck('message')
        ->filter(fn (array $m): bool => ! isset($m['method']) && ($m['id'] ?? null) === 'ask-perm-1')
        ->values();

    expect($permResponses)->toHaveCount(1)
        ->and($permResponses->first()['result']['outcome'])->toBe([
            'outcome' => 'selected',
            'optionId' => 'reject-plan',
        ]);

    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/183/permissions');
    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/183/permissions/decisions');
    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/183/finish' && $r['status'] === 'completed');
})->with([
    'server expired' => [true],
    'local 300s timeout' => [false],
]);

it('batches ask chunks respecting 100-item count cap, strictly increasing sequence, and transient retry', function (): void {
    ($this->installAgy)('ask_many_chunks');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 304, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 84], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/304/claim' => Http::response([
            'job' => ['id' => 304, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 84], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/84' => Http::response([
            'ask' => [
                'id' => 84,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'Stream many chunks',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/84/chunks' => Http::sequence()
            ->push(['message' => 'Temporary 500'], 500)
            ->push(['appended' => 100, 'last_sequence' => 100, 'message_status' => 'pending'], 201)
            ->push(['appended' => 25, 'last_sequence' => 125, 'message_status' => 'pending'], 201),
        'https://keystone.test/api/companion/asks/84/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/asks/84/finish' => Http::response([
            'message' => ['id' => 84, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $chunkRequests = collect(Http::recorded())
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/84/chunks')
        ->values();

    expect($chunkRequests)->toHaveCount(3)
        ->and(count($chunkRequests[0]['chunks']))->toBe(100)
        ->and(count($chunkRequests[1]['chunks']))->toBe(100)
        ->and(count($chunkRequests[2]['chunks']))->toBe(25);

    $delivered = array_merge($chunkRequests[1]['chunks'], $chunkRequests[2]['chunks']);
    expect(array_column($delivered, 'sequence'))->toBe(range(1, 125))
        ->and(implode('', array_column($delivered, 'text')))->not->toContain('Ignored thought');
});

it('splits and batches oversized ask chunks within the 32768-byte per-request cap', function (): void {
    ($this->installAgy)('ask_oversized_chunks');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 305, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 85], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/305/claim' => Http::response([
            'job' => ['id' => 305, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 85], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/85' => Http::response([
            'ask' => [
                'id' => 85,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'Stream oversized chunks',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/85/chunks' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'message_status' => 'pending',
        ], 201),
        'https://keystone.test/api/companion/asks/85/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/asks/85/finish' => Http::response([
            'message' => ['id' => 85, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $chunkRequests = collect(Http::recorded())
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/85/chunks')
        ->values();

    expect($chunkRequests->count())->toBeGreaterThanOrEqual(3);

    $allDelivered = [];
    foreach ($chunkRequests as $req) {
        $batchBytes = array_sum(array_map(static fn (array $c): int => strlen($c['text']), $req['chunks']));
        expect($batchBytes)->toBeLessThanOrEqual(32768);
        array_push($allDelivered, ...$req['chunks']);
    }

    $sequences = array_column($allDelivered, 'sequence');
    expect($sequences)->toBe(range(1, count($allDelivered)))
        ->and(implode('', array_column($allDelivered, 'text')))->toBe(
            str_repeat('A', 40000).str_repeat('B', 20000).str_repeat('C', 20000),
        );
});

it('converts tool_call read paths to repo-relative, drops outside-repo/symlinks, dedupes, and caps at 50', function (): void {
    $realRepo = realpath($this->repoDir);
    symlink('/etc/hosts', $realRepo.'/outside-link');

    $paths = [
        ['kind' => 'read', 'path' => $realRepo.'/docs/../README.md', 'update' => 'tool_call'],
        ['kind' => 'read', 'path' => 'docs/guide.md', 'update' => 'tool_call_update'],
        ['kind' => 'read', 'path' => $realRepo.'/README.md', 'update' => 'tool_call'], // duplicate
        ['kind' => 'read', 'path' => '/etc/passwd', 'update' => 'tool_call'],
        ['kind' => 'read', 'path' => '../other-repo/.env', 'update' => 'tool_call'],
        ['kind' => 'read', 'path' => $realRepo.'-sibling/file.php', 'update' => 'tool_call'],
        ['kind' => 'read', 'path' => $realRepo.'/outside-link', 'update' => 'tool_call'],
        ['kind' => 'read', 'path' => '~/.gemini/settings.json', 'update' => 'tool_call'],
        ['kind' => 'edit', 'path' => $realRepo.'/ignored-edit.php', 'update' => 'tool_call'],
        ['kind' => 'execute', 'path' => $realRepo.'/ignored-exec.php', 'update' => 'tool_call'],
    ];

    for ($i = 1; $i <= 55; $i++) {
        $paths[] = ['kind' => 'read', 'path' => "{$realRepo}/src/File{$i}.php", 'update' => 'tool_call'];
    }

    ($this->installAgy)('ask_files_read', [
        'FAKE_ACP_READ_PATHS' => json_encode($paths, JSON_THROW_ON_ERROR),
    ]);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 306, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 86], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/306/claim' => Http::response([
            'job' => ['id' => 306, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 86], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/86' => Http::response([
            'ask' => [
                'id' => 86,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'List files',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/86/chunks' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'message_status' => 'pending',
        ], 201),
        'https://keystone.test/api/companion/asks/86/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/asks/86/finish' => Http::response([
            'message' => ['id' => 86, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $finishRequest = collect(Http::recorded())
        ->map(fn (array $pair): Request => $pair[0])
        ->first(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/86/finish');

    expect($finishRequest)->not->toBeNull()
        ->and($finishRequest['files_read'])->toHaveCount(50)
        ->and($finishRequest['files_read'][0])->toBe('README.md')
        ->and($finishRequest['files_read'][1])->toBe('docs/guide.md')
        ->and($finishRequest['files_read'][2])->toBe('src/File1.php')
        ->and($finishRequest['files_read'])->not->toContain('/etc/passwd')
        ->and($finishRequest['files_read'])->not->toContain('outside-link')
        ->and($finishRequest['files_read'])->not->toContain('ignored-edit.php')
        ->and($finishRequest['files_read'])->not->toContain('ignored-exec.php');
});

it('finishes failed with a short user-facing reason when the agent crashes during an ask', function (): void {
    ($this->installAgy)('crash_during_prompt');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 307, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 87], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/307/claim' => Http::response([
            'job' => ['id' => 307, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 87], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/87' => Http::response([
            'ask' => [
                'id' => 87,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'Crash?',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/87/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/asks/87/finish' => Http::response([
            'message' => ['id' => 87, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/asks/87/finish'
            && $request['status'] === 'failed'
            && filled($request['failure_reason'])
            && strlen((string) $request['failure_reason']) <= 1000;
    });
});

it('sends session/cancel, stops the process, and finishes failed when the 5-minute ask timeout elapses', function (string $scenario): void {
    ($this->installAgy)($scenario);
    $this->advanceStepCallback = function (): int {
        $chunkPosted = collect(Http::recorded())
            ->contains(fn (array $pair): bool => $pair[0]->url() === 'https://keystone.test/api/companion/asks/88/chunks');

        return $chunkPosted ? 120 : 2;
    };

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 308, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 88], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/308/claim' => Http::response([
            'job' => ['id' => 308, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 88], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/88' => Http::response([
            'ask' => [
                'id' => 88,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'Hang forever',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/88/chunks' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'message_status' => 'pending',
        ], 201),
        'https://keystone.test/api/companion/asks/88/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/asks/88/finish' => Http::response([
            'message' => ['id' => 88, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $cancelNotification = collect(($this->readLog)())
        ->where('event', 'received')
        ->pluck('message')
        ->first(fn (array $m): bool => ($m['method'] ?? null) === 'session/cancel');

    expect($cancelNotification)->not->toBeNull();

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/asks/88/finish'
            && $request['status'] === 'failed'
            && str_contains(strtolower((string) $request['failure_reason']), 'timed out');
    });
})->with([
    'agent exits on session/cancel' => ['ask_hang'],
    'agent ignores session/cancel' => ['ask_hang_ignore_cancel'],
]);

it('fails the ask without spawning agy when the project is not linked', function (): void {
    ($this->installAgy)('ask_success');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 309, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 89], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/309/claim' => Http::response([
            'job' => ['id' => 309, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 89], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/89' => Http::response([
            'ask' => [
                'id' => 89,
                'ai_conversation_id' => 12,
                'project_id' => 999,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'Unlinked project?',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/89/finish' => Http::response([
            'message' => ['id' => 89, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    expect(($this->readLog)())->toBe([]);

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/asks/89/finish'
            && $request['status'] === 'failed'
            && str_contains((string) $request['failure_reason'], '999');
    });
});

it('runs an ask concurrently with an active agent run, enforces one ask at a time, and keeps heartbeats and permission polling independent', function (): void {
    ($this->installAgy)('ask_success');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 401, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 91], 'status' => 'pending'],
                    ['id' => 402, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 92], 'status' => 'pending'],
                    ['id' => 403, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 93], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/401/claim' => Http::response([
            'job' => ['id' => 401, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 91], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/402/claim' => Http::response([
            'job' => ['id' => 402, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 92], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/91' => Http::response([
            'run' => [
                'id' => 91,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-91',
                'prompt' => 'Run concurrently',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/91/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/91/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/91/waiting' => Http::response([
            'run' => ['id' => 91, 'status' => 'waiting_for_user', 'waiting_since' => '2026-11-30T20:00:01+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/91/replies' => Http::response([
            'cancel_requested' => true,
            'replies' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/91/finish' => Http::response([
            'run' => ['id' => 91, 'status' => 'cancelled'],
        ], 200),
        'https://keystone.test/api/companion/jobs/401/fail' => Http::response([
            'job' => ['id' => 401, 'status' => 'failed'],
        ], 200),
        'https://keystone.test/api/companion/asks/92' => Http::response([
            'ask' => [
                'id' => 92,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'Concurrent ask?',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/92/chunks' => Http::response([
            'appended' => 2,
            'last_sequence' => 2,
            'message_status' => 'pending',
        ], 201),
        'https://keystone.test/api/companion/asks/92/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/asks/92/finish' => Http::response([
            'message' => ['id' => 92, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    // Job 403 (second concurrent ask) was NOT claimed while 402 was active.
    Http::assertNotSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/jobs/403/claim');

    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/runs/91/permissions/decisions');
    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/runs/91/waiting');
    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/runs/91/finish' && $r['status'] === 'cancelled');
    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/92/finish' && $r['status'] === 'completed');

    $startedEntries = collect(($this->readLog)())->where('event', 'started')->values();
    expect($startedEntries)->toHaveCount(2);

    $cwds = $startedEntries->map(fn (array $e): string => (string) realpath($e['cwd']))->all();
    expect($cwds)->toContain(realpath($this->repoDir))
        ->and($cwds)->toContain(realpath($this->dataDir.'/worktrees/run-91'));

    $gitStatus = trim((new Process(['git', '-C', $this->repoDir, 'status', '--porcelain']))->mustRun()->getOutput());
    expect($gitStatus)->toBe('');
});

it('sends one follow-up prompt in the same session when an ask turn ends with no text and completes with the follow-up answer', function (): void {
    ($this->installAgy)('ask_empty_then_answer');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 310, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 94], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/310/claim' => Http::response([
            'job' => ['id' => 310, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 94], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/94' => Http::response([
            'ask' => [
                'id' => 94,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'What does README say?',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/94/chunks' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'message_status' => 'pending',
        ], 201),
        'https://keystone.test/api/companion/asks/94/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/asks/94/finish' => Http::response([
            'message' => ['id' => 94, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $prompts = collect(($this->readLog)())
        ->where('event', 'received')
        ->pluck('message')
        ->filter(fn (array $m): bool => ($m['method'] ?? null) === 'session/prompt')
        ->values();

    expect($prompts)->toHaveCount(2)
        ->and($prompts[1]['params']['sessionId'])->toBe($prompts[0]['params']['sessionId'])
        ->and($prompts[1]['params']['prompt'][0]['text'])->toBe(
            'Shell commands and tools were not available. Using only what you have already read (and more file reads if needed), write your answer to the question now.',
        );

    $chunkRequests = collect(Http::recorded())
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/94/chunks')
        ->values();

    $combined = $chunkRequests->flatMap(fn (Request $r): array => $r['chunks'])->pluck('text')->implode('');
    expect($combined)->toBe('Recovered answer from read files.');

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/asks/94/finish'
            && $request['status'] === 'completed'
            && $request['files_read'] === ['README.md'];
    });
});

it('marks the ask failed when the single empty-answer follow-up prompt also produces no text', function (): void {
    ($this->installAgy)('ask_empty_twice');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 311, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 95], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/311/claim' => Http::response([
            'job' => ['id' => 311, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 95], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/95' => Http::response([
            'ask' => [
                'id' => 95,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'Why is it empty?',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/95/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/asks/95/finish' => Http::response([
            'message' => ['id' => 95, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $prompts = collect(($this->readLog)())
        ->where('event', 'received')
        ->pluck('message')
        ->filter(fn (array $m): bool => ($m['method'] ?? null) === 'session/prompt')
        ->values();

    expect($prompts)->toHaveCount(2);

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/asks/95/finish'
            && $request['status'] === 'failed'
            && $request['failure_reason'] === 'The agent ended without an answer.';
    });
});

it('stops ask, sends session/cancel, answers pending permissions as cancelled, and sends no more chunks when decisions returns cancel_requested', function (): void {
    ($this->installAgy)('ask_permission');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 313, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 96], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/313/claim' => Http::response([
            'job' => ['id' => 313, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 96], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/96' => Http::response([
            'ask' => [
                'id' => 96,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'Cancel while waiting approval',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/96/permissions' => Http::response([
            'permission' => ['id' => 953, 'acp_request_id' => 'ask-perm-1', 'status' => 'pending'],
        ], 201),
        'https://keystone.test/api/companion/asks/96/permissions/decisions' => function () {
            $permissionPosted = collect(Http::recorded())
                ->contains(fn (array $pair): bool => $pair[0]->url() === 'https://keystone.test/api/companion/asks/96/permissions');

            return Http::response([
                'cancel_requested' => $permissionPosted,
                'decisions' => [],
            ], 200);
        },
        'https://keystone.test/api/companion/asks/96/chunks' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'message_status' => 'pending',
            'cancel_requested' => false,
        ], 201),
        'https://keystone.test/api/companion/asks/96/finish' => Http::response([
            'message' => ['id' => 96, 'status' => 'cancelled'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $received = collect(($this->readLog)())->where('event', 'received')->pluck('message');
    $cancelNotification = $received->first(fn (array $m): bool => ($m['method'] ?? null) === 'session/cancel');
    $permResponses = $received
        ->filter(fn (array $m): bool => ! isset($m['method']) && ($m['id'] ?? null) === 'ask-perm-1')
        ->values();

    expect($cancelNotification)->not->toBeNull()
        ->and($permResponses)->toHaveCount(1)
        ->and($permResponses->first()['result']['outcome'])->toBe(['outcome' => 'cancelled']);

    Http::assertNotSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/96/chunks');
    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/96/finish' && $r['status'] === 'cancelled');
});

it('stops ask and sends no further chunk batches when chunks endpoint returns cancel_requested', function (string $scenario): void {
    ($this->installAgy)($scenario);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 314, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 97], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/314/claim' => Http::response([
            'job' => ['id' => 314, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 97], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/97' => Http::response([
            'ask' => [
                'id' => 97,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'Cancel via chunks response',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/97/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/asks/97/chunks' => Http::response([
            'appended' => 0,
            'last_sequence' => 0,
            'message_status' => 'cancelled',
            'cancel_requested' => true,
        ], 200),
        'https://keystone.test/api/companion/asks/97/finish' => Http::response([
            'message' => ['id' => 97, 'status' => 'cancelled'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $chunkRequests = collect(Http::recorded())
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/97/chunks')
        ->values();

    expect($chunkRequests)->toHaveCount(1);

    if ($scenario === 'ask_hang') {
        $cancelNotification = collect(($this->readLog)())
            ->where('event', 'received')
            ->pluck('message')
            ->first(fn (array $m): bool => ($m['method'] ?? null) === 'session/cancel');

        expect($cancelNotification)->not->toBeNull();
    }

    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/97/finish' && $r['status'] === 'cancelled');
})->with([
    'hanging ask cancelled on first chunk' => ['ask_hang'],
    'multi-batch chunks cancelled on first batch' => ['ask_oversized_chunks'],
]);

it('reports tools_used with files_read, mcp_calls, and commands alongside top-level files_read on finish', function (): void {
    ($this->installAgy)('ask_tools_used');

    $reportedPermissions = [];
    $deliveredIds = [];

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 315, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 98], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/315/claim' => Http::response([
            'job' => ['id' => 315, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 98], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/98' => Http::response([
            'ask' => [
                'id' => 98,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'Run tools and report usage',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/98/permissions' => function (Request $request) use (&$reportedPermissions) {
            $id = count($reportedPermissions) + 960;
            $reportedPermissions[] = [
                'id' => $id,
                'acp_request_id' => $request['acp_request_id'],
            ];

            return Http::response([
                'permission' => ['id' => $id, 'acp_request_id' => $request['acp_request_id'], 'status' => 'pending'],
            ], 201);
        },
        'https://keystone.test/api/companion/asks/98/permissions/decisions' => function () use (&$reportedPermissions, &$deliveredIds) {
            $decisions = [];
            $outcomeByRequest = [
                'tu-perm-1' => ['allowed', 'allow-cmd'],
                'tu-perm-2' => ['allowed', 'allow-cmd'],
                'tu-perm-3' => ['denied', 'reject-plan'],
                'tu-perm-4' => ['allowed', 'allow-cmd'],
                'tu-perm-5' => ['denied', 'reject-plan'],
            ];

            foreach ($reportedPermissions as $entry) {
                $acpId = $entry['acp_request_id'];
                if (isset($deliveredIds[$acpId])) {
                    continue;
                }

                $deliveredIds[$acpId] = true;
                [$status, $optionId] = $outcomeByRequest[$acpId];
                $decisions[] = [
                    'id' => $entry['id'],
                    'acp_request_id' => $acpId,
                    'status' => $status,
                    'chosen_option_id' => $optionId,
                ];
            }

            return Http::response([
                'cancel_requested' => false,
                'decisions' => $decisions,
            ], 200);
        },
        'https://keystone.test/api/companion/asks/98/chunks' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'message_status' => 'pending',
            'cancel_requested' => false,
        ], 201),
        'https://keystone.test/api/companion/asks/98/finish' => Http::response([
            'message' => ['id' => 98, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $finishRequest = collect(Http::recorded())
        ->map(fn (array $pair): Request => $pair[0])
        ->first(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/98/finish');

    expect($finishRequest)->not->toBeNull()
        ->and($finishRequest['status'])->toBe('completed')
        ->and($finishRequest['files_read'])->toBe([
            '.agents/skills/clean-code/SKILL.md',
            'README.md',
        ])
        ->and($finishRequest['tools_used']['files_read'] ?? null)->toBe([
            '.agents/skills/clean-code/SKILL.md',
            'README.md',
        ])
        ->and($finishRequest['tools_used']['mcp_calls'] ?? null)->toBe([
            ['server' => 'mcp', 'tool' => 'mem_context', 'outcome' => 'failed'],
            ['server' => 'engram', 'tool' => 'mem_search', 'outcome' => 'allowed'],
            ['server' => 'keystone', 'tool' => 'add_task', 'outcome' => 'denied'],
        ])
        ->and($finishRequest['tools_used']['commands'] ?? null)->toBe([
            ['text' => 'php artisan test --compact', 'outcome' => 'allowed'],
            ['text' => 'vendor/bin/pest --fail', 'outcome' => 'failed'],
            ['text' => 'rm -rf tmp', 'outcome' => 'denied'],
        ]);
});

it('polls ask decisions every 500 ms while a permission is pending, reverts to 2 s after decision, and applies the decision once', function (string $decisionStatus, ?string $optionId): void {
    $finishFile = $this->dataDir.'/finish-ask.flag';
    ($this->installAgy)('ask_permission', ['FAKE_ACP_FINISH_FILE' => $finishFile]);

    $pumpIntervals = [];
    $permissionPostedAt = null;
    $decidedAt = null;
    $finishAt = null;
    $decisionPollTimes = [];
    $pendingPollsBeforeDecision = 0;

    $this->sleepMillisecondsCallback = function (int $milliseconds) use (&$pumpIntervals, &$finishAt, $finishFile): void {
        $pumpIntervals[] = $milliseconds;
        $this->clock->advanceMilliseconds($milliseconds);

        if ($finishAt !== null && $this->clock->now()->gte($finishAt) && ! is_file($finishFile)) {
            touch($finishFile);
        }
    };

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 316, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 99], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/316/claim' => Http::response([
            'job' => ['id' => 316, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 99], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/99' => Http::response([
            'ask' => [
                'id' => 99,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'Fast decision poll?',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/99/permissions' => function () use (&$permissionPostedAt) {
            $permissionPostedAt = $this->clock->now();

            return Http::response([
                'permission' => ['id' => 970, 'acp_request_id' => 'ask-perm-1', 'status' => 'pending'],
            ], 201);
        },
        'https://keystone.test/api/companion/asks/99/permissions/decisions' => function () use (
            &$permissionPostedAt,
            &$decidedAt,
            &$finishAt,
            &$decisionPollTimes,
            &$pendingPollsBeforeDecision,
            $decisionStatus,
            $optionId,
        ) {
            $decisionPollTimes[] = $this->clock->now();

            if ($permissionPostedAt === null) {
                return Http::response(['cancel_requested' => false, 'decisions' => []], 200);
            }

            if ($decidedAt === null) {
                $pendingPollsBeforeDecision++;

                if ($pendingPollsBeforeDecision < 4) {
                    return Http::response(['cancel_requested' => false, 'decisions' => []], 200);
                }

                $decidedAt = $this->clock->now();
                $finishAt = $decidedAt->addMilliseconds(4500);
            }

            return Http::response([
                'cancel_requested' => false,
                'decisions' => [
                    [
                        'id' => 970,
                        'acp_request_id' => 'ask-perm-1',
                        'status' => $decisionStatus,
                        'chosen_option_id' => $optionId,
                    ],
                ],
            ], 200);
        },
        'https://keystone.test/api/companion/asks/99/chunks' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'message_status' => 'pending',
            'cancel_requested' => false,
        ], 201),
        'https://keystone.test/api/companion/asks/99/finish' => Http::response([
            'message' => ['id' => 99, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    expect($pumpIntervals)->not->toBeEmpty()
        ->and(array_values(array_unique($pumpIntervals)))->toBe([100])
        ->and($permissionPostedAt)->not->toBeNull()
        ->and($decidedAt)->not->toBeNull();

    $pendingPolls = array_values(array_filter(
        $decisionPollTimes,
        fn (CarbonImmutable $t): bool => $t->gte($permissionPostedAt) && $t->lte($decidedAt),
    ));

    expect($pendingPolls)->toHaveCount(4)
        ->and((int) $permissionPostedAt->diffInMilliseconds($pendingPolls[0]))->toBeLessThanOrEqual(500);

    for ($i = 1; $i < count($pendingPolls); $i++) {
        expect((int) $pendingPolls[$i - 1]->diffInMilliseconds($pendingPolls[$i]))->toBe(500);
    }

    $postDecisionPolls = array_values(array_filter(
        $decisionPollTimes,
        fn (CarbonImmutable $t): bool => $t->gt($decidedAt),
    ));

    expect($postDecisionPolls)->toHaveCount(2)
        ->and((int) $decidedAt->diffInMilliseconds($postDecisionPolls[0]))->toBe(2000)
        ->and((int) $postDecisionPolls[0]->diffInMilliseconds($postDecisionPolls[1]))->toBe(2000);

    $permResponses = collect(($this->readLog)())
        ->where('event', 'received')
        ->pluck('message')
        ->filter(fn (array $m): bool => ! isset($m['method']) && ($m['id'] ?? null) === 'ask-perm-1')
        ->values();

    expect($permResponses)->toHaveCount(1);
})->with([
    'allowed decision' => ['allowed', 'allow-cmd'],
    'expired decision' => ['expired', null],
]);

it('keeps the 2 s decision poll interval on active asks when no permission is pending', function (): void {
    $finishFile = $this->dataDir.'/finish-wait-ask.flag';
    ($this->installAgy)('wait_file', ['FAKE_ACP_FINISH_FILE' => $finishFile]);

    $finishAt = $this->clock->now()->addMilliseconds(6500);
    $decisionPollTimes = [];

    $this->sleepMillisecondsCallback = function (int $milliseconds) use ($finishAt, $finishFile): void {
        $this->clock->advanceMilliseconds($milliseconds);

        if ($this->clock->now()->gte($finishAt) && ! is_file($finishFile)) {
            touch($finishFile);
        }
    };

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 317, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 100], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/317/claim' => Http::response([
            'job' => ['id' => 317, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 100], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/100' => Http::response([
            'ask' => [
                'id' => 100,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'Slow poll without permissions?',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/100/chunks' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'message_status' => 'pending',
            'cancel_requested' => false,
        ], 201),
        'https://keystone.test/api/companion/asks/100/permissions/decisions' => function () use (&$decisionPollTimes) {
            $decisionPollTimes[] = $this->clock->now();

            return Http::response(['cancel_requested' => false, 'decisions' => []], 200);
        },
        'https://keystone.test/api/companion/asks/100/finish' => Http::response([
            'message' => ['id' => 100, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    expect(count($decisionPollTimes))->toBeGreaterThanOrEqual(2);

    for ($i = 1; $i < count($decisionPollTimes); $i++) {
        expect((int) $decisionPollTimes[$i - 1]->diffInMilliseconds($decisionPollTimes[$i]))->toBe(2000);
    }
});

it('flushes queued ask chunks every 300 ms while streaming, skips empty ticks, keeps 2 s decision polling, and final-flushes trailing chunks before finish', function (): void {
    $streamDir = createTempTestDir('keystone-companion-ask-stream');

    try {
        ($this->installAgy)('ask_stream', ['FAKE_ACP_STREAM_DIR' => $streamDir]);

        $pushStream = static function (string $filename, array $payload) use ($streamDir): void {
            $tmp = $streamDir.'/'.$filename.'.tmp';
            $target = $streamDir.'/'.$filename.'.json';
            file_put_contents($tmp, json_encode($payload, JSON_THROW_ON_ERROR));
            rename($tmp, $target);

            $deadline = microtime(true) + 0.5;
            while (is_file($target) && microtime(true) < $deadline) {
                usleep(2_000);
            }
            usleep(2_000);
        };

        $chunkMessage = static fn (string $text): array => [
            'jsonrpc' => '2.0',
            'method' => 'session/update',
            'params' => [
                'sessionId' => 'sess-fake-1',
                'update' => [
                    'sessionUpdate' => 'agent_message_chunk',
                    'content' => ['type' => 'text', 'text' => $text],
                ],
            ],
        ];

        $pumpIntervals = [];
        $streamStartedAt = null;
        $sentSteps = [];
        $chunkEvents = [];
        $decisionPollTimes = [];
        $finishAt = null;

        $this->sleepMillisecondsCallback = function (int $milliseconds) use (
            &$pumpIntervals,
            &$streamStartedAt,
            &$sentSteps,
            $streamDir,
            $pushStream,
            $chunkMessage,
        ): void {
            $pumpIntervals[] = $milliseconds;
            $this->clock->advanceMilliseconds($milliseconds);

            if (! is_file($streamDir.'/prompted.flag')) {
                usleep(10_000);

                return;
            }

            $streamStartedAt ??= $this->clock->now();
            $elapsed = (int) $streamStartedAt->diffInMilliseconds($this->clock->now());

            if (isset($sentSteps[$elapsed])) {
                return;
            }
            $sentSteps[$elapsed] = true;

            $chunksByElapsed = [
                100 => 'A',
                200 => 'B',
                300 => 'C',
                400 => 'D',
                500 => 'E',
                600 => 'F',
                700 => 'G',
                // 800..3800 ms: intentionally empty queue gap (3100 ms), spanning two 2 s decision polls
                3900 => 'H',
            ];

            if (isset($chunksByElapsed[$elapsed])) {
                $pushStream(sprintf('%04d-chunk', $elapsed), $chunkMessage($chunksByElapsed[$elapsed]));
            }

            if ($elapsed === 4000) {
                $pushStream('4000-1-chunk', $chunkMessage('I'));
                $pushStream('4000-2-finish', ['finish' => true]);
            }
        };

        Http::fake([
            'https://keystone.test/api/companion/heartbeat' => Http::sequence()
                ->push([
                    'heartbeat_interval' => 15,
                    'jobs' => [
                        ['id' => 318, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 101], 'status' => 'pending'],
                    ],
                ], 200)
                ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
            'https://keystone.test/api/companion/jobs/318/claim' => Http::response([
                'job' => ['id' => 318, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 101], 'status' => 'claimed'],
            ], 200),
            'https://keystone.test/api/companion/asks/101' => Http::response([
                'ask' => [
                    'id' => 101,
                    'ai_conversation_id' => 12,
                    'project_id' => 7,
                    'status' => 'pending',
                    'project_context' => 'Context',
                    'history' => [],
                    'question' => 'Stream chunks every 300 ms?',
                ],
            ], 200),
            'https://keystone.test/api/companion/asks/101/chunks' => function (Request $request) use (&$chunkEvents) {
                $chunkEvents[] = [
                    'at' => $this->clock->now(),
                    'chunks' => $request['chunks'],
                ];

                return Http::response([
                    'appended' => count($request['chunks']),
                    'last_sequence' => $request['chunks'][array_key_last($request['chunks'])]['sequence'],
                    'message_status' => 'pending',
                    'cancel_requested' => false,
                ], 201);
            },
            'https://keystone.test/api/companion/asks/101/permissions/decisions' => function () use (&$decisionPollTimes) {
                $decisionPollTimes[] = $this->clock->now();

                return Http::response(['cancel_requested' => false, 'decisions' => []], 200);
            },
            'https://keystone.test/api/companion/asks/101/finish' => function () use (&$finishAt) {
                $finishAt = $this->clock->now();

                return Http::response([
                    'message' => ['id' => 101, 'status' => 'completed'],
                ], 200);
            },
        ]);

        $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

        expect($pumpIntervals)->not->toBeEmpty()
            ->and(array_values(array_unique($pumpIntervals)))->toBe([100])
            ->and($streamStartedAt)->not->toBeNull()
            ->and($finishAt)->not->toBeNull();

        $offsets = array_map(
            fn (array $event): int => (int) $streamStartedAt->diffInMilliseconds($event['at']),
            $chunkEvents,
        );

        // +100ms initial flush, then +400ms (+300), +700ms (+300), empty gap 800..3800ms (0 requests), +3900ms resume, +4000ms final flush before finish.
        expect($offsets)->toBe([100, 400, 700, 3900, 4000])
            ->and(array_column($chunkEvents[0]['chunks'], 'text'))->toBe(['A'])
            ->and(array_column($chunkEvents[1]['chunks'], 'text'))->toBe(['B', 'C', 'D'])
            ->and(array_column($chunkEvents[2]['chunks'], 'text'))->toBe(['E', 'F', 'G'])
            ->and(array_column($chunkEvents[3]['chunks'], 'text'))->toBe(['H'])
            ->and(array_column($chunkEvents[4]['chunks'], 'text'))->toBe(['I']);

        $allDelivered = array_merge(...array_column($chunkEvents, 'chunks'));
        expect(array_column($allDelivered, 'sequence'))->toBe(range(1, 9))
            ->and(implode('', array_column($allDelivered, 'text')))->toBe('ABCDEFGHI')
            ->and($chunkEvents[4]['at']->lte($finishAt))->toBeTrue();

        $recorded = collect(Http::recorded())->map(fn (array $pair): Request => $pair[0])->values();
        $lastChunkIdx = $recorded->filter(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/101/chunks')->keys()->last();
        $finishIdx = $recorded->search(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/101/finish');
        expect($lastChunkIdx)->toBeLessThan($finishIdx);

        // Decision polls stayed on the 2 s cadence throughout.
        expect(count($decisionPollTimes))->toBeGreaterThanOrEqual(2);
        for ($i = 1; $i < count($decisionPollTimes); $i++) {
            expect((int) $decisionPollTimes[$i - 1]->diffInMilliseconds($decisionPollTimes[$i]))->toBe(2000);
        }
    } finally {
        removeTempTestDir($streamDir);
    }
});

it('keeps 500 ms pending permission polling separate from 300 ms ask chunk flushing and reverts to 2 s after decision', function (): void {
    $streamDir = createTempTestDir('keystone-companion-ask-perm-stream');

    try {
        ($this->installAgy)('ask_stream', ['FAKE_ACP_STREAM_DIR' => $streamDir]);

        $pushStream = static function (string $filename, array $payload) use ($streamDir): void {
            $tmp = $streamDir.'/'.$filename.'.tmp';
            $target = $streamDir.'/'.$filename.'.json';
            file_put_contents($tmp, json_encode($payload, JSON_THROW_ON_ERROR));
            rename($tmp, $target);

            $deadline = microtime(true) + 0.5;
            while (is_file($target) && microtime(true) < $deadline) {
                usleep(2_000);
            }
            usleep(2_000);
        };

        $chunkMessage = static fn (string $text): array => [
            'jsonrpc' => '2.0',
            'method' => 'session/update',
            'params' => [
                'sessionId' => 'sess-fake-1',
                'update' => [
                    'sessionUpdate' => 'agent_message_chunk',
                    'content' => ['type' => 'text', 'text' => $text],
                ],
            ],
        ];

        $streamStartedAt = null;
        $sentSteps = [];
        $permissionPostedAt = null;
        $decidedAt = null;
        $pendingPollsBeforeDecision = 0;
        $decisionPollTimes = [];
        $chunkEvents = [];
        $postDecisionStartedAt = null;

        $this->sleepMillisecondsCallback = function (int $milliseconds) use (
            &$streamStartedAt,
            &$sentSteps,
            &$decidedAt,
            &$postDecisionStartedAt,
            $streamDir,
            $pushStream,
            $chunkMessage,
        ): void {
            $this->clock->advanceMilliseconds($milliseconds);

            if (! is_file($streamDir.'/prompted.flag')) {
                usleep(10_000);

                return;
            }

            $streamStartedAt ??= $this->clock->now();
            $elapsed = (int) $streamStartedAt->diffInMilliseconds($this->clock->now());

            if ($elapsed === 100 && ! isset($sentSteps['perm'])) {
                $sentSteps['perm'] = true;
                $pushStream('0100-perm', [
                    'jsonrpc' => '2.0',
                    'id' => 'stream-perm-1',
                    'method' => 'session/request_permission',
                    'params' => [
                        'sessionId' => 'sess-fake-1',
                        'toolCall' => [
                            'toolCallId' => 'tc-stream-1',
                            'title' => 'Run tests',
                            'kind' => 'execute',
                        ],
                        'options' => [
                            ['optionId' => 'allow-cmd', 'name' => 'Allow once', 'kind' => 'allow_once'],
                            ['optionId' => 'reject-plan', 'name' => 'Reject', 'kind' => 'reject_once'],
                        ],
                    ],
                ]);

                return;
            }

            if ($decidedAt === null) {
                usleep(10_000);

                return;
            }

            $postDecisionStartedAt ??= $this->clock->now();
            $postElapsed = (int) $postDecisionStartedAt->diffInMilliseconds($this->clock->now());

            if (isset($sentSteps['post_'.$postElapsed])) {
                return;
            }
            $sentSteps['post_'.$postElapsed] = true;

            if ($postElapsed === 0) {
                $pushStream('1000-chunk', $chunkMessage('One '));
            } elseif ($postElapsed === 100) {
                $pushStream('1100-chunk', $chunkMessage('Two '));
            } elseif ($postElapsed === 300) {
                $pushStream('1300-chunk', $chunkMessage('Three '));
            } elseif ($postElapsed === 600) {
                $pushStream('1600-chunk', $chunkMessage('Four'));
            } elseif ($postElapsed === 2200) {
                $pushStream('3200-finish', ['finish' => true]);
            }
        };

        Http::fake([
            'https://keystone.test/api/companion/heartbeat' => Http::sequence()
                ->push([
                    'heartbeat_interval' => 15,
                    'jobs' => [
                        ['id' => 319, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 102], 'status' => 'pending'],
                    ],
                ], 200)
                ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
            'https://keystone.test/api/companion/jobs/319/claim' => Http::response([
                'job' => ['id' => 319, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 102], 'status' => 'claimed'],
            ], 200),
            'https://keystone.test/api/companion/asks/102' => Http::response([
                'ask' => [
                    'id' => 102,
                    'ai_conversation_id' => 12,
                    'project_id' => 7,
                    'status' => 'pending',
                    'project_context' => 'Context',
                    'history' => [],
                    'question' => 'Permission then stream',
                ],
            ], 200),
            'https://keystone.test/api/companion/asks/102/permissions' => function () use (&$permissionPostedAt) {
                $permissionPostedAt = $this->clock->now();

                return Http::response([
                    'permission' => ['id' => 980, 'acp_request_id' => 'stream-perm-1', 'status' => 'pending'],
                ], 201);
            },
            'https://keystone.test/api/companion/asks/102/permissions/decisions' => function () use (
                &$permissionPostedAt,
                &$decidedAt,
                &$pendingPollsBeforeDecision,
                &$decisionPollTimes,
            ) {
                $decisionPollTimes[] = $this->clock->now();

                if ($permissionPostedAt === null) {
                    return Http::response(['cancel_requested' => false, 'decisions' => []], 200);
                }

                if ($decidedAt === null) {
                    $pendingPollsBeforeDecision++;

                    if ($pendingPollsBeforeDecision < 3) {
                        return Http::response(['cancel_requested' => false, 'decisions' => []], 200);
                    }

                    $decidedAt = $this->clock->now();
                }

                return Http::response([
                    'cancel_requested' => false,
                    'decisions' => [
                        [
                            'id' => 980,
                            'acp_request_id' => 'stream-perm-1',
                            'status' => 'allowed',
                            'chosen_option_id' => 'allow-cmd',
                        ],
                    ],
                ], 200);
            },
            'https://keystone.test/api/companion/asks/102/chunks' => function (Request $request) use (&$chunkEvents) {
                $chunkEvents[] = [
                    'at' => $this->clock->now(),
                    'chunks' => $request['chunks'],
                ];

                return Http::response([
                    'appended' => count($request['chunks']),
                    'last_sequence' => $request['chunks'][array_key_last($request['chunks'])]['sequence'],
                    'message_status' => 'pending',
                    'cancel_requested' => false,
                ], 201);
            },
            'https://keystone.test/api/companion/asks/102/finish' => Http::response([
                'message' => ['id' => 102, 'status' => 'completed'],
            ], 200),
        ]);

        $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

        expect($permissionPostedAt)->not->toBeNull()
            ->and($decidedAt)->not->toBeNull()
            ->and($postDecisionStartedAt)->not->toBeNull();

        // While permission was pending and queue was empty, zero chunk requests were sent.
        $chunksWhilePending = array_filter(
            $chunkEvents,
            fn (array $e): bool => $e['at']->lte($decidedAt),
        );
        expect($chunksWhilePending)->toBe([]);

        // Pending permission polls were 500 ms apart; post-decision poll reverted to 2000 ms.
        $pendingPolls = array_values(array_filter(
            $decisionPollTimes,
            fn (CarbonImmutable $t): bool => $t->gte($permissionPostedAt) && $t->lte($decidedAt),
        ));
        expect($pendingPolls)->toHaveCount(3);
        for ($i = 1; $i < count($pendingPolls); $i++) {
            expect((int) $pendingPolls[$i - 1]->diffInMilliseconds($pendingPolls[$i]))->toBe(500);
        }

        $postDecisionPolls = array_values(array_filter(
            $decisionPollTimes,
            fn (CarbonImmutable $t): bool => $t->gt($decidedAt),
        ));
        expect($postDecisionPolls)->not->toBeEmpty()
            ->and((int) $decidedAt->diffInMilliseconds($postDecisionPolls[0]))->toBe(2000);

        // Chunks after decision flushed every 300 ms (0, 300, 600 relative to stream resume).
        $chunkOffsets = array_map(
            fn (array $e): int => (int) $postDecisionStartedAt->diffInMilliseconds($e['at']),
            $chunkEvents,
        );
        expect($chunkOffsets)->toBe([0, 300, 600]);
    } finally {
        removeTempTestDir($streamDir);
    }
});

it('fails the ask before launching when a Claude Code ask has no claude-agent-acp adapter on PATH', function (): void {
    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 311, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 91, 'agent' => 'claude-code'], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/311/claim' => Http::response([
            'job' => ['id' => 311, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 91, 'agent' => 'claude-code'], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/91' => Http::response([
            'ask' => [
                'id' => 91,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'Claude?',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/91/finish' => Http::response([
            'message' => ['id' => 91, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    expect(($this->readLog)())->toBe([]);

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/asks/91/finish'
            && $request['status'] === 'failed'
            && str_contains((string) $request['failure_reason'], 'claude-agent-acp');
    });
});

it('runs a Claude Code ask through claude-agent-acp in default mode without the agy arguments', function (): void {
    ($this->installAgy)('ask_success', [], 'claude-agent-acp');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 312, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 92, 'agent' => 'claude-code'], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/312/claim' => Http::response([
            'job' => ['id' => 312, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 92, 'agent' => 'claude-code'], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/92' => Http::response([
            'ask' => [
                'id' => 92,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'Claude?',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/92/chunks' => Http::response(['ok' => true], 200),
        'https://keystone.test/api/companion/asks/92/permissions/decisions' => Http::response(['decisions' => []], 200),
        'https://keystone.test/api/companion/asks/92/finish' => Http::response([
            'message' => ['id' => 92, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $logEntries = ($this->readLog)();
    $started = collect($logEntries)->firstWhere('event', 'started');
    $received = collect($logEntries)->where('event', 'received')->pluck('message');
    $setMode = $received->first(fn (array $m): bool => ($m['method'] ?? null) === 'session/set_mode');

    expect($started['argv'])->toBe([])
        ->and($setMode['params']['modeId'] ?? null)->toBe('default');
});

it('applies the selected Claude Code model and effort with set_config_option before the prompt', function (): void {
    ($this->installAgy)('ask_success', [], 'claude-agent-acp');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 313, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 93, 'agent' => 'claude-code', 'model_id' => 'opus', 'effort_id' => 'high'], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/313/claim' => Http::response([
            'job' => ['id' => 313, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 93, 'agent' => 'claude-code', 'model_id' => 'opus', 'effort_id' => 'high'], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/93' => Http::response([
            'ask' => [
                'id' => 93,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'Claude?',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/93/chunks' => Http::response(['ok' => true], 200),
        'https://keystone.test/api/companion/asks/93/permissions/decisions' => Http::response(['decisions' => []], 200),
        'https://keystone.test/api/companion/asks/93/finish' => Http::response([
            'message' => ['id' => 93, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $methods = collect(($this->readLog)())
        ->where('event', 'received')
        ->pluck('message')
        ->map(fn (array $message): ?string => $message['method'] ?? null)
        ->filter()
        ->values()
        ->all();
    $selections = collect(($this->readLog)())
        ->where('event', 'received')
        ->pluck('message')
        ->filter(fn (array $message): bool => ($message['method'] ?? null) === 'session/set_config_option')
        ->map(fn (array $message): array => [$message['params']['configId'], $message['params']['value']])
        ->values()
        ->all();

    expect($selections)->toBe([['model', 'opus'], ['effort', 'high']])
        ->and(array_search('session/set_model', $methods, true))->toBeFalse()
        ->and(array_search('session/prompt', $methods, true))->toBeGreaterThan(array_search('session/set_config_option', $methods, true));

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/asks/93/finish'
        && $request['status'] === 'completed');
});

it('applies the selected Codex model and reasoning effort with set_config_option before the prompt', function (): void {
    ($this->installAgy)('ask_success', [], 'codex-acp');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 313, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 93, 'agent' => 'codex', 'model_id' => 'gpt-6-luna', 'effort_id' => 'high'], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/313/claim' => Http::response([
            'job' => ['id' => 313, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 93, 'agent' => 'codex', 'model_id' => 'gpt-6-luna', 'effort_id' => 'high'], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/93' => Http::response([
            'ask' => [
                'id' => 93,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'Claude?',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/93/chunks' => Http::response(['ok' => true], 200),
        'https://keystone.test/api/companion/asks/93/permissions/decisions' => Http::response(['decisions' => []], 200),
        'https://keystone.test/api/companion/asks/93/finish' => Http::response([
            'message' => ['id' => 93, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $methods = collect(($this->readLog)())
        ->where('event', 'received')
        ->pluck('message')
        ->map(fn (array $message): ?string => $message['method'] ?? null)
        ->filter()
        ->values()
        ->all();
    $selections = collect(($this->readLog)())
        ->where('event', 'received')
        ->pluck('message')
        ->filter(fn (array $message): bool => ($message['method'] ?? null) === 'session/set_config_option')
        ->map(fn (array $message): array => [$message['params']['configId'], $message['params']['value']])
        ->values()
        ->all();

    expect($selections)->toBe([['model', 'gpt-6-luna'], ['reasoning_effort', 'high']])
        ->and(array_search('session/set_model', $methods, true))->toBeFalse()
        ->and(array_search('session/prompt', $methods, true))->toBeGreaterThan(array_search('session/set_config_option', $methods, true));

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/asks/93/finish'
        && $request['status'] === 'completed');
});

it('sends the folder the Ask command runs in with each permission request', function (): void {
    ($this->installAgy)('ask_permission');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 321, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 283], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/321/claim' => Http::response([
            'job' => ['id' => 321, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 283], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/283' => Http::response([
            'ask' => [
                'id' => 283,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'Run tests?',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/283/permissions' => Http::response([
            'permission' => ['id' => 961, 'acp_request_id' => 'ask-perm-1', 'status' => 'pending'],
        ], 201),
        'https://keystone.test/api/companion/asks/283/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [
                ['id' => 961, 'acp_request_id' => 'ask-perm-1', 'status' => 'allowed', 'chosen_option_id' => 'allow-cmd'],
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/283/chunks' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'message_status' => 'pending',
            'cancel_requested' => false,
        ], 201),
        'https://keystone.test/api/companion/asks/283/finish' => Http::response([
            'message' => ['id' => 283, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/asks/283/permissions'
        && $request['folder'] === realpath($this->repoDir));
});

it('sends the command text with each Ask permission request when the tool call carries it', function (): void {
    ($this->installAgy)('ask_permission', [
        'FAKE_ACP_PERMISSION_TITLE' => 'Run command',
        'FAKE_ACP_PERMISSION_COMMAND' => 'cat .env',
    ]);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 322, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 284], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/322/claim' => Http::response([
            'job' => ['id' => 322, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 284], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/284' => Http::response([
            'ask' => [
                'id' => 284,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'Read the secrets?',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/284/permissions' => Http::response([
            'permission' => ['id' => 962, 'acp_request_id' => 'ask-perm-1', 'status' => 'pending'],
        ], 201),
        'https://keystone.test/api/companion/asks/284/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [
                ['id' => 962, 'acp_request_id' => 'ask-perm-1', 'status' => 'allowed', 'chosen_option_id' => 'allow-cmd'],
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/284/chunks' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'message_status' => 'pending',
            'cancel_requested' => false,
        ], 201),
        'https://keystone.test/api/companion/asks/284/finish' => Http::response([
            'message' => ['id' => 284, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/asks/284/permissions'
        && $request['command'] === 'cat .env');
});
