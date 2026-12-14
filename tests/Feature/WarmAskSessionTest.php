<?php

use App\Contracts\Clock;
use App\Contracts\Sleeper;
use App\Data\CompanionAskDetailData;
use App\Data\CompanionConfigData;
use App\Services\AgentDetector;
use App\Services\AskAgentStarter;
use App\Services\AskPromptBuilder;
use App\Services\ConfigStore;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->configDir = createTempTestDir('keystone-companion-warm-cfg');
    $this->dataDir = createTempTestDir('keystone-companion-warm-data');
    $this->fakeBinDir = createTempTestDir('keystone-companion-warm-bin');
    $this->repoDir = createTempTestDir('keystone-companion-warm-repo');
    $this->otherRepoDir = createTempTestDir('keystone-companion-warm-repo2');
    $this->logFile = $this->dataDir.'/acp-log.jsonl';

    foreach ([$this->repoDir, $this->otherRepoDir] as $dir) {
        (new Process(['git', 'init', '-b', 'main', $dir]))->mustRun();
        (new Process(['git', '-C', $dir, 'config', 'user.email', 'test@example.com']))->mustRun();
        (new Process(['git', '-C', $dir, 'config', 'user.name', 'Test User']))->mustRun();
        file_put_contents($dir.'/README.md', "# Demo\n");
        (new Process(['git', '-C', $dir, 'add', '.']))->mustRun();
        (new Process(['git', '-C', $dir, 'commit', '-m', 'Initial commit']))->mustRun();
    }

    $store = new ConfigStore($this->configDir, $this->dataDir);
    $store->save(new CompanionConfigData(
        server: 'https://keystone.test',
        token: 'kc_warm_device_token_12345',
        links: [
            7 => realpath($this->repoDir),
            8 => realpath($this->otherRepoDir),
        ],
    ));

    $this->app->instance(ConfigStore::class, $store);
    $this->app->instance(AgentDetector::class, new AgentDetector($this->fakeBinDir));

    $this->clock = new class implements Clock
    {
        public CarbonImmutable $current;

        public function __construct()
        {
            $this->current = CarbonImmutable::parse('2026-12-02 10:00:00');
        }

        public function now(): CarbonImmutable
        {
            return $this->current;
        }

        public function advanceSeconds(int $seconds): void
        {
            $this->current = $this->current->addSeconds($seconds);
        }

        public function advanceMilliseconds(int $milliseconds): void
        {
            $this->current = $this->current->addMilliseconds($milliseconds);
        }
    };
    $this->app->instance(Clock::class, $this->clock);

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
            $this->testCase->clock->advanceSeconds(1);
        }
    });

    $this->installAgy = function (string $scenario = 'ask_success', array $extraEnv = []): void {
        $fixture = realpath(__DIR__.'/../Fixtures/fake-acp-agent.php');
        $defaultModels = json_encode([
            'currentModelId' => 'gemini-4-neon-high',
            'availableModels' => [
                ['modelId' => 'gemini-4-neon-high', 'name' => 'Gemini 4 Neon (High)'],
                ['modelId' => 'gemini-4-neon-low', 'name' => 'Gemini 4 Neon (Low)'],
                ['modelId' => 'gemini-4-carbon-medium', 'name' => 'Gemini 4 Carbon (Medium)'],
            ],
        ], JSON_THROW_ON_ERROR);

        $mergedEnv = array_merge([
            'FAKE_ACP_MODELS' => $defaultModels,
        ], $extraEnv);

        $envPrefix = '';
        foreach ($mergedEnv as $key => $value) {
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

        $path = $this->fakeBinDir.'/agy';
        file_put_contents($path, $script);
        chmod($path, 0755);
    };

    $this->readAskLog = function (): array {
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
    removeTempTestDir($this->otherRepoDir ?? null);
});

it('builds a compact first prompt capped by MAX_PROJECT_CONTEXT_BYTES with repository read guidance, and follow-up with only the question', function (): void {
    $builder = new AskPromptBuilder;
    $longContext = str_repeat('Project context line with UTF-8 café. ', 300);

    $ask = new CompanionAskDetailData(
        id: 10,
        conversationId: 1,
        projectId: 7,
        status: 'pending',
        projectContext: $longContext,
        history: [
            ['role' => 'user', 'content' => 'Earlier question'],
            ['role' => 'assistant', 'content' => 'Earlier answer'],
        ],
        question: '  What is the architecture?  ',
        previousAssistantMessageId: null,
    );

    $firstPrompt = $builder->build($ask);
    $followUp = $builder->buildFollowUp($ask);

    expect(AskPromptBuilder::MAX_PROJECT_CONTEXT_BYTES)->toBeGreaterThan(0)
        ->and(strlen($firstPrompt))->toBeLessThan(strlen($longContext))
        ->and($firstPrompt)->toContain('read')
        ->and($firstPrompt)->toContain('repository')
        ->and($firstPrompt)->toContain('Earlier question')
        ->and($firstPrompt)->toContain('What is the architecture?')
        ->and(mb_check_encoding($firstPrompt, 'UTF-8'))->toBeTrue()
        ->and($followUp)->toBe('What is the architecture?');
});

it('applies session/set_model after session/set_mode plan and sends model_used and timings in /finish', function (): void {
    ($this->installAgy)('ask_success');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    [
                        'id' => 601,
                        'type' => 'ask_agent',
                        'payload' => ['ai_message_id' => 101, 'model_id' => 'gemini-4-neon-low'],
                        'status' => 'pending',
                        'created_at' => '2026-12-02T09:59:58+00:00',
                    ],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/601/claim' => Http::response([
            'job' => [
                'id' => 601,
                'type' => 'ask_agent',
                'payload' => ['ai_message_id' => 101, 'model_id' => 'gemini-4-neon-low'],
                'status' => 'claimed',
                'created_at' => '2026-12-02T09:59:58+00:00',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/101' => Http::response([
            'ask' => [
                'id' => 101,
                'ai_conversation_id' => 20,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'ADR-001',
                'history' => [],
                'question' => 'Explain?',
                'previous_assistant_message_id' => null,
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/101/chunks' => Http::response(['appended' => 2, 'last_sequence' => 2, 'message_status' => 'pending'], 201),
        'https://keystone.test/api/companion/asks/*/permissions/decisions' => Http::response(['cancel_requested' => false, 'decisions' => []], 200),
        'https://keystone.test/api/companion/asks/101/finish' => Http::response(['message' => ['id' => 101, 'status' => 'completed']], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $received = collect(($this->readAskLog)())->where('event', 'received')->pluck('message');
    expect($received->pluck('method')->filter()->values()->all())->toBe([
        'initialize',
        'session/new',
        'session/set_mode',
        'session/set_model',
        'session/prompt',
    ]);

    $setModel = $received->first(fn (array $m): bool => ($m['method'] ?? null) === 'session/set_model');
    expect($setModel['params']['modelId'])->toBe('gemini-4-neon-low');

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/asks/101/finish'
            && $request['status'] === 'completed'
            && $request['model_used'] === 'gemini-4-neon-low'
            && is_int($request['pickup_ms']) && $request['pickup_ms'] >= 2000
            && is_int($request['setup_ms']) && $request['setup_ms'] >= 0
            && is_int($request['answer_ms']) && $request['answer_ms'] >= 0;
    });
});

it('falls back to default model and reports actual model_used when session/set_model fails', function (): void {
    ($this->installAgy)('ask_success', ['FAKE_ACP_SET_MODEL_ERROR' => '1']);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    [
                        'id' => 602,
                        'type' => 'ask_agent',
                        'payload' => ['ai_message_id' => 102, 'model_id' => 'unknown-model'],
                        'status' => 'pending',
                        'created_at' => '2026-12-02T09:59:59+00:00',
                    ],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/602/claim' => Http::response([
            'job' => [
                'id' => 602,
                'type' => 'ask_agent',
                'payload' => ['ai_message_id' => 102, 'model_id' => 'unknown-model'],
                'status' => 'claimed',
                'created_at' => '2026-12-02T09:59:59+00:00',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/102' => Http::response([
            'ask' => [
                'id' => 102,
                'ai_conversation_id' => 21,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'ADR-001',
                'history' => [],
                'question' => 'Fallback works?',
                'previous_assistant_message_id' => null,
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/102/chunks' => Http::response(['appended' => 2, 'last_sequence' => 2, 'message_status' => 'pending'], 201),
        'https://keystone.test/api/companion/asks/*/permissions/decisions' => Http::response(['cancel_requested' => false, 'decisions' => []], 200),
        'https://keystone.test/api/companion/asks/102/finish' => Http::response(['message' => ['id' => 102, 'status' => 'completed']], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $methods = collect(($this->readAskLog)())
        ->where('event', 'received')
        ->pluck('message.method')
        ->filter()
        ->values()
        ->all();

    expect($methods)->toBe([
        'initialize',
        'session/new',
        'session/set_mode',
        'session/set_model',
        'session/prompt',
    ]);

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/asks/102/finish'
            && $request['status'] === 'completed'
            && $request['model_used'] === 'gemini-4-neon-high';
    });
});

it('reuses warm session for the same conversation sending only the new question, and switches model via session/set_model', function (): void {
    ($this->installAgy)('ask_success');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response([
            'heartbeat_interval' => 15,
            'jobs' => [],
        ], 200),
        'https://keystone.test/api/companion/jobs' => Http::sequence()
            ->push([
                'poll_interval' => 3,
                'jobs' => [
                    [
                        'id' => 610,
                        'type' => 'ask_agent',
                        'payload' => ['ai_message_id' => 110, 'model_id' => 'gemini-4-neon-low'],
                        'status' => 'pending',
                        'created_at' => '2026-12-02T10:00:01+00:00',
                    ],
                ],
            ], 200)
            ->push([
                'poll_interval' => 3,
                'jobs' => [
                    [
                        'id' => 611,
                        'type' => 'ask_agent',
                        'payload' => ['ai_message_id' => 111, 'model_id' => 'gemini-4-carbon-medium'],
                        'status' => 'pending',
                        'created_at' => '2026-12-02T10:00:06+00:00',
                    ],
                ],
            ], 200)
            ->whenEmpty(Http::response(['poll_interval' => 3, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/610/claim' => Http::response([
            'job' => ['id' => 610, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 110, 'model_id' => 'gemini-4-neon-low'], 'status' => 'claimed', 'created_at' => '2026-12-02T10:00:01+00:00'],
        ], 200),
        'https://keystone.test/api/companion/jobs/611/claim' => Http::response([
            'job' => ['id' => 611, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 111, 'model_id' => 'gemini-4-carbon-medium'], 'status' => 'claimed', 'created_at' => '2026-12-02T10:00:06+00:00'],
        ], 200),
        'https://keystone.test/api/companion/asks/110' => Http::response([
            'ask' => [
                'id' => 110,
                'ai_conversation_id' => 30,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'UNIQUE_PROJECT_CONTEXT_MARKER',
                'history' => [],
                'question' => 'First question?',
                'previous_assistant_message_id' => null,
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/111' => Http::response([
            'ask' => [
                'id' => 111,
                'ai_conversation_id' => 30,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'UNIQUE_PROJECT_CONTEXT_MARKER',
                'history' => [
                    ['role' => 'user', 'content' => 'First question?'],
                    ['role' => 'assistant', 'content' => 'The README says Demo.'],
                ],
                'question' => 'Follow-up question?',
                'previous_assistant_message_id' => 110,
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/110/chunks' => Http::response(['appended' => 2, 'last_sequence' => 2, 'message_status' => 'pending'], 201),
        'https://keystone.test/api/companion/asks/*/permissions/decisions' => Http::response(['cancel_requested' => false, 'decisions' => []], 200),
        'https://keystone.test/api/companion/asks/110/finish' => Http::response(['message' => ['id' => 110, 'status' => 'completed']], 200),
        'https://keystone.test/api/companion/asks/111/chunks' => Http::response(['appended' => 2, 'last_sequence' => 2, 'message_status' => 'pending'], 201),
        'https://keystone.test/api/companion/asks/111/finish' => Http::response(['message' => ['id' => 111, 'status' => 'completed']], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 2])->assertExitCode(0);

    $askLog = ($this->readAskLog)();
    $started = collect($askLog)->where('event', 'started')->values();
    $received = collect($askLog)->where('event', 'received')->pluck('message')->values();
    $prompts = $received->filter(fn (array $m): bool => ($m['method'] ?? null) === 'session/prompt')->values();

    expect($started)->toHaveCount(1)
        ->and($received->pluck('method')->filter()->values()->all())->toBe([
            'initialize',
            'session/new',
            'session/set_mode',
            'session/set_model',
            'session/prompt',
            'session/set_model',
            'session/prompt',
        ])
        ->and($prompts)->toHaveCount(2)
        ->and($prompts[0]['params']['prompt'][0]['text'])->toContain('UNIQUE_PROJECT_CONTEXT_MARKER')
        ->and($prompts[0]['params']['prompt'][0]['text'])->toContain('First question?')
        ->and($prompts[1]['params']['prompt'][0]['text'])->toBe('Follow-up question?')
        ->and($prompts[1]['params']['prompt'][0]['text'])->not->toContain('UNIQUE_PROJECT_CONTEXT_MARKER');

    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/110/finish' && $r['model_used'] === 'gemini-4-neon-low');
    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/111/finish' && $r['model_used'] === 'gemini-4-carbon-medium');
});

it('skips setup completely when reusing a warm session with the same model', function (): void {
    ($this->installAgy)('ask_success');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200),
        'https://keystone.test/api/companion/jobs' => Http::sequence()
            ->push([
                'poll_interval' => 3,
                'jobs' => [
                    ['id' => 612, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 112, 'model_id' => 'gemini-4-neon-low'], 'status' => 'pending', 'created_at' => '2026-12-02T10:00:01+00:00'],
                ],
            ], 200)
            ->push([
                'poll_interval' => 3,
                'jobs' => [
                    ['id' => 613, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 113, 'model_id' => 'gemini-4-neon-low'], 'status' => 'pending', 'created_at' => '2026-12-02T10:00:06+00:00'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['poll_interval' => 3, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/612/claim' => Http::response(['job' => ['id' => 612, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 112, 'model_id' => 'gemini-4-neon-low'], 'status' => 'claimed', 'created_at' => '2026-12-02T10:00:01+00:00']], 200),
        'https://keystone.test/api/companion/jobs/613/claim' => Http::response(['job' => ['id' => 613, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 113, 'model_id' => 'gemini-4-neon-low'], 'status' => 'claimed', 'created_at' => '2026-12-02T10:00:06+00:00']], 200),
        'https://keystone.test/api/companion/asks/112' => Http::response([
            'ask' => [
                'id' => 112, 'ai_conversation_id' => 31, 'project_id' => 7, 'status' => 'pending',
                'project_context' => 'CTX', 'history' => [], 'question' => 'Q1', 'previous_assistant_message_id' => null,
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/113' => Http::response([
            'ask' => [
                'id' => 113, 'ai_conversation_id' => 31, 'project_id' => 7, 'status' => 'pending',
                'project_context' => 'CTX', 'history' => [['role' => 'user', 'content' => 'Q1'], ['role' => 'assistant', 'content' => 'A1']],
                'question' => 'Q2', 'previous_assistant_message_id' => 112,
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/112/chunks' => Http::response(['appended' => 2, 'last_sequence' => 2, 'message_status' => 'pending'], 201),
        'https://keystone.test/api/companion/asks/*/permissions/decisions' => Http::response(['cancel_requested' => false, 'decisions' => []], 200),
        'https://keystone.test/api/companion/asks/112/finish' => Http::response(['message' => ['id' => 112, 'status' => 'completed']], 200),
        'https://keystone.test/api/companion/asks/113/chunks' => Http::response(['appended' => 2, 'last_sequence' => 2, 'message_status' => 'pending'], 201),
        'https://keystone.test/api/companion/asks/113/finish' => Http::response(['message' => ['id' => 113, 'status' => 'completed']], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 2])->assertExitCode(0);

    $methods = collect(($this->readAskLog)())->where('event', 'received')->pluck('message.method')->filter()->values()->all();
    expect($methods)->toBe([
        'initialize',
        'session/new',
        'session/set_mode',
        'session/set_model',
        'session/prompt',
        'session/prompt',
    ]);

    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/113/finish'
        && $r['setup_ms'] === 0
        && $r['model_used'] === 'gemini-4-neon-low');
});

it('starts a fresh session on conversation change, project change, or previous_assistant_message_id mismatch', function (int $secondConvId, int $secondProjectId, ?int $secondPrevId): void {
    ($this->installAgy)('ask_success');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200),
        'https://keystone.test/api/companion/jobs' => Http::sequence()
            ->push(['poll_interval' => 3, 'jobs' => [['id' => 620, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 120], 'status' => 'pending', 'created_at' => '2026-12-02T10:00:01+00:00']]], 200)
            ->push(['poll_interval' => 3, 'jobs' => [['id' => 621, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 121], 'status' => 'pending', 'created_at' => '2026-12-02T10:00:06+00:00']]], 200)
            ->whenEmpty(Http::response(['poll_interval' => 3, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/620/claim' => Http::response(['job' => ['id' => 620, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 120], 'status' => 'claimed', 'created_at' => '2026-12-02T10:00:01+00:00']], 200),
        'https://keystone.test/api/companion/jobs/621/claim' => Http::response(['job' => ['id' => 621, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 121], 'status' => 'claimed', 'created_at' => '2026-12-02T10:00:06+00:00']], 200),
        'https://keystone.test/api/companion/asks/120' => Http::response([
            'ask' => [
                'id' => 120, 'ai_conversation_id' => 40, 'project_id' => 7, 'status' => 'pending',
                'project_context' => 'FIRST_CTX', 'history' => [], 'question' => 'Q1', 'previous_assistant_message_id' => null,
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/121' => Http::response([
            'ask' => [
                'id' => 121, 'ai_conversation_id' => $secondConvId, 'project_id' => $secondProjectId, 'status' => 'pending',
                'project_context' => 'FRESH_CTX_FOR_SECOND', 'history' => [['role' => 'user', 'content' => 'Prior']],
                'question' => 'Q2', 'previous_assistant_message_id' => $secondPrevId,
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/120/chunks' => Http::response(['appended' => 2, 'last_sequence' => 2, 'message_status' => 'pending'], 201),
        'https://keystone.test/api/companion/asks/*/permissions/decisions' => Http::response(['cancel_requested' => false, 'decisions' => []], 200),
        'https://keystone.test/api/companion/asks/120/finish' => Http::response(['message' => ['id' => 120, 'status' => 'completed']], 200),
        'https://keystone.test/api/companion/asks/121/chunks' => Http::response(['appended' => 2, 'last_sequence' => 2, 'message_status' => 'pending'], 201),
        'https://keystone.test/api/companion/asks/121/finish' => Http::response(['message' => ['id' => 121, 'status' => 'completed']], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 2])->assertExitCode(0);

    $askLog = ($this->readAskLog)();
    $started = collect($askLog)->where('event', 'started')->values();
    $prompts = collect($askLog)->where('event', 'received')->pluck('message')
        ->filter(fn (array $m): bool => ($m['method'] ?? null) === 'session/prompt')
        ->values();

    expect($started)->toHaveCount(2)
        ->and($prompts)->toHaveCount(2)
        ->and($prompts[1]['params']['prompt'][0]['text'])->toContain('FRESH_CTX_FOR_SECOND')
        ->and($prompts[1]['params']['prompt'][0]['text'])->toContain('Q2');
})->with([
    'different conversation' => [41, 7, 120],
    'different project' => [40, 8, 120],
    'edited history or cloud turn in between' => [40, 7, 999],
]);

it('starts a fresh session on retry after failure and when the warm process died between questions', function (bool $crashFirst): void {
    $extraEnv = $crashFirst
        ? ['FAKE_ACP_CRASH_ONCE_FILE' => $this->dataDir.'/crash-once.marker']
        : ['FAKE_ACP_EXIT_AFTER_PROMPT' => '1'];

    ($this->installAgy)('ask_success', $extraEnv);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200),
        'https://keystone.test/api/companion/jobs' => Http::sequence()
            ->push(['poll_interval' => 3, 'jobs' => [['id' => 630, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 130], 'status' => 'pending', 'created_at' => '2026-12-02T10:00:01+00:00']]], 200)
            ->push(['poll_interval' => 3, 'jobs' => [['id' => 631, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 131], 'status' => 'pending', 'created_at' => '2026-12-02T10:00:06+00:00']]], 200)
            ->whenEmpty(Http::response(['poll_interval' => 3, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/630/claim' => Http::response(['job' => ['id' => 630, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 130], 'status' => 'claimed', 'created_at' => '2026-12-02T10:00:01+00:00']], 200),
        'https://keystone.test/api/companion/jobs/631/claim' => Http::response(['job' => ['id' => 631, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 131], 'status' => 'claimed', 'created_at' => '2026-12-02T10:00:06+00:00']], 200),
        'https://keystone.test/api/companion/asks/130' => Http::response([
            'ask' => [
                'id' => 130, 'ai_conversation_id' => 50, 'project_id' => 7, 'status' => 'pending',
                'project_context' => 'CTX_1', 'history' => [], 'question' => 'Q1', 'previous_assistant_message_id' => null,
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/131' => Http::response([
            'ask' => [
                'id' => 131, 'ai_conversation_id' => 50, 'project_id' => 7, 'status' => 'pending',
                'project_context' => 'FRESH_RETRY_OR_DEAD_CTX', 'history' => [], 'question' => 'Q2', 'previous_assistant_message_id' => $crashFirst ? null : 130,
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/130/chunks' => Http::response(['appended' => 2, 'last_sequence' => 2, 'message_status' => 'pending'], 201),
        'https://keystone.test/api/companion/asks/*/permissions/decisions' => Http::response(['cancel_requested' => false, 'decisions' => []], 200),
        'https://keystone.test/api/companion/asks/130/finish' => Http::response(['message' => ['id' => 130, 'status' => $crashFirst ? 'failed' : 'completed']], 200),
        'https://keystone.test/api/companion/asks/131/chunks' => Http::response(['appended' => 2, 'last_sequence' => 2, 'message_status' => 'pending'], 201),
        'https://keystone.test/api/companion/asks/131/finish' => Http::response(['message' => ['id' => 131, 'status' => 'completed']], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 2])->assertExitCode(0);

    $askLog = ($this->readAskLog)();
    $started = collect($askLog)->where('event', 'started')->values();
    $prompts = collect($askLog)->where('event', 'received')->pluck('message')
        ->filter(fn (array $m): bool => ($m['method'] ?? null) === 'session/prompt')
        ->values();

    expect($started)->toHaveCount(2)
        ->and($prompts->last()['params']['prompt'][0]['text'])->toContain('FRESH_RETRY_OR_DEAD_CTX');

    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/131/finish' && $r['status'] === 'completed');
})->with([
    'first ask crashed during prompt (retry starts fresh)' => [true],
    'warm process exited after first answer' => [false],
]);

it('closes the warm session after the 10-minute idle timeout and starts fresh on the next question', function (): void {
    expect(AskAgentStarter::WARM_IDLE_TIMEOUT_SECONDS)->toBe(600);

    ($this->installAgy)('ask_success');

    $heartbeatCount = 0;
    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => function () use (&$heartbeatCount) {
            $heartbeatCount++;

            if ($heartbeatCount === 1) {
                return Http::response([
                    'heartbeat_interval' => 15,
                    'jobs' => [
                        ['id' => 640, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 140], 'status' => 'pending', 'created_at' => '2026-12-02T10:00:00+00:00'],
                    ],
                ], 200);
            }

            if ($heartbeatCount === 3) {
                // Advance simulated clock past 10 minutes before the next ask arrives.
                $this->clock->advanceSeconds(650);

                return Http::response([
                    'heartbeat_interval' => 15,
                    'jobs' => [
                        ['id' => 641, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 141], 'status' => 'pending', 'created_at' => $this->clock->now()->toIso8601String()],
                    ],
                ], 200);
            }

            return Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200);
        },
        'https://keystone.test/api/companion/jobs' => Http::response(['poll_interval' => 3, 'jobs' => []], 200),
        'https://keystone.test/api/companion/jobs/640/claim' => Http::response(['job' => ['id' => 640, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 140], 'status' => 'claimed']], 200),
        'https://keystone.test/api/companion/jobs/641/claim' => Http::response(['job' => ['id' => 641, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 141], 'status' => 'claimed']], 200),
        'https://keystone.test/api/companion/asks/140' => Http::response([
            'ask' => [
                'id' => 140, 'ai_conversation_id' => 60, 'project_id' => 7, 'status' => 'pending',
                'project_context' => 'CTX_BEFORE_IDLE', 'history' => [], 'question' => 'Q1', 'previous_assistant_message_id' => null,
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/141' => Http::response([
            'ask' => [
                'id' => 141, 'ai_conversation_id' => 60, 'project_id' => 7, 'status' => 'pending',
                'project_context' => 'CTX_AFTER_IDLE_EXPIRY', 'history' => [['role' => 'user', 'content' => 'Q1']], 'question' => 'Q2', 'previous_assistant_message_id' => 140,
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/140/chunks' => Http::response(['appended' => 2, 'last_sequence' => 2, 'message_status' => 'pending'], 201),
        'https://keystone.test/api/companion/asks/*/permissions/decisions' => Http::response(['cancel_requested' => false, 'decisions' => []], 200),
        'https://keystone.test/api/companion/asks/140/finish' => Http::response(['message' => ['id' => 140, 'status' => 'completed']], 200),
        'https://keystone.test/api/companion/asks/141/chunks' => Http::response(['appended' => 2, 'last_sequence' => 2, 'message_status' => 'pending'], 201),
        'https://keystone.test/api/companion/asks/141/finish' => Http::response(['message' => ['id' => 141, 'status' => 'completed']], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 4])->assertExitCode(0);

    $askLog = ($this->readAskLog)();
    $started = collect($askLog)->where('event', 'started')->values();
    $prompts = collect($askLog)->where('event', 'received')->pluck('message')
        ->filter(fn (array $m): bool => ($m['method'] ?? null) === 'session/prompt')
        ->values();

    expect($started)->toHaveCount(2)
        ->and($prompts)->toHaveCount(2)
        ->and($prompts[1]['params']['prompt'][0]['text'])->toContain('CTX_AFTER_IDLE_EXPIRY');
});

it('keeps agent runs unaffected when a warm ask session exists and reuses the warm ask afterwards', function (): void {
    ($this->installAgy)('ask_success');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 650, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 150], 'status' => 'pending', 'created_at' => '2026-12-02T10:00:00+00:00'],
                ],
            ], 200)
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 651, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 95], 'status' => 'pending', 'created_at' => '2026-12-02T10:00:15+00:00'],
                    ['id' => 652, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 151], 'status' => 'pending', 'created_at' => '2026-12-02T10:00:15+00:00'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs' => Http::response(['poll_interval' => 3, 'jobs' => []], 200),
        'https://keystone.test/api/companion/jobs/650/claim' => Http::response(['job' => ['id' => 650, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 150], 'status' => 'claimed']], 200),
        'https://keystone.test/api/companion/jobs/651/claim' => Http::response(['job' => ['id' => 651, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 95], 'status' => 'claimed']], 200),
        'https://keystone.test/api/companion/jobs/652/claim' => Http::response(['job' => ['id' => 652, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 151], 'status' => 'claimed']], 200),
        'https://keystone.test/api/companion/asks/150' => Http::response([
            'ask' => [
                'id' => 150, 'ai_conversation_id' => 70, 'project_id' => 7, 'status' => 'pending',
                'project_context' => 'WARM_CTX', 'history' => [], 'question' => 'First ask', 'previous_assistant_message_id' => null,
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/151' => Http::response([
            'ask' => [
                'id' => 151, 'ai_conversation_id' => 70, 'project_id' => 7, 'status' => 'pending',
                'project_context' => 'WARM_CTX', 'history' => [['role' => 'user', 'content' => 'First ask']], 'question' => 'Second ask', 'previous_assistant_message_id' => 150,
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/150/chunks' => Http::response(['appended' => 2, 'last_sequence' => 2, 'message_status' => 'pending'], 201),
        'https://keystone.test/api/companion/asks/*/permissions/decisions' => Http::response(['cancel_requested' => false, 'decisions' => []], 200),
        'https://keystone.test/api/companion/asks/150/finish' => Http::response(['message' => ['id' => 150, 'status' => 'completed']], 200),
        'https://keystone.test/api/companion/asks/151/chunks' => Http::response(['appended' => 2, 'last_sequence' => 2, 'message_status' => 'pending'], 201),
        'https://keystone.test/api/companion/asks/151/finish' => Http::response(['message' => ['id' => 151, 'status' => 'completed']], 200),
        'https://keystone.test/api/companion/runs/95' => Http::response([
            'run' => ['id' => 95, 'agent' => 'antigravity', 'status' => 'pending', 'project_id' => 7, 'branch_name' => 'keystone/run-95', 'prompt' => 'Run work'],
        ], 200),
        'https://keystone.test/api/companion/runs/95/events' => Http::response(['appended' => 1, 'last_sequence' => 1, 'run_status' => 'running'], 201),
        'https://keystone.test/api/companion/runs/95/permissions/decisions' => Http::response(['cancel_requested' => false, 'decisions' => []], 200),
        'https://keystone.test/api/companion/runs/95/waiting' => Http::response(['run' => ['id' => 95, 'status' => 'waiting_for_user', 'waiting_since' => '2026-12-02T10:00:16+00:00']], 200),
        'https://keystone.test/api/companion/runs/95/replies' => Http::response(['cancel_requested' => true, 'replies' => []], 200),
        'https://keystone.test/api/companion/runs/95/finish' => Http::response(['run' => ['id' => 95, 'status' => 'cancelled']], 200),
        'https://keystone.test/api/companion/jobs/651/fail' => Http::response(['job' => ['id' => 651, 'status' => 'failed']], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 2])->assertExitCode(0);

    $askLog = ($this->readAskLog)();
    $started = collect($askLog)->where('event', 'started')->values();
    $cwds = $started->map(fn (array $e): string => (string) realpath($e['cwd']))->all();

    // Exactly 2 job processes: 1 warm ask process in repoDir + 1 agent run process in worktree.
    expect($started)->toHaveCount(2)
        ->and($cwds)->toContain(realpath($this->repoDir))
        ->and($cwds)->toContain(realpath($this->dataDir.'/worktrees/run-95'));

    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/runs/95/waiting');
    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/runs/95/finish' && $r['status'] === 'cancelled');
    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/151/finish' && $r['status'] === 'completed' && $r['setup_ms'] === 0);
});

it('discards the warm session after server cancellation and starts fresh on the next question', function (): void {
    ($this->installAgy)('ask_success');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200),
        'https://keystone.test/api/companion/jobs' => Http::sequence()
            ->push(['poll_interval' => 3, 'jobs' => [['id' => 660, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 160], 'status' => 'pending', 'created_at' => '2026-12-02T10:00:01+00:00']]], 200)
            ->push(['poll_interval' => 3, 'jobs' => [['id' => 661, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 161], 'status' => 'pending', 'created_at' => '2026-12-02T10:00:06+00:00']]], 200)
            ->push(['poll_interval' => 3, 'jobs' => [['id' => 662, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 162], 'status' => 'pending', 'created_at' => '2026-12-02T10:00:12+00:00']]], 200)
            ->whenEmpty(Http::response(['poll_interval' => 3, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/660/claim' => Http::response(['job' => ['id' => 660, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 160], 'status' => 'claimed']], 200),
        'https://keystone.test/api/companion/jobs/661/claim' => Http::response(['job' => ['id' => 661, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 161], 'status' => 'claimed']], 200),
        'https://keystone.test/api/companion/jobs/662/claim' => Http::response(['job' => ['id' => 662, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 162], 'status' => 'claimed']], 200),
        'https://keystone.test/api/companion/asks/160' => Http::response([
            'ask' => ['id' => 160, 'ai_conversation_id' => 80, 'project_id' => 7, 'status' => 'pending', 'project_context' => 'CTX_1', 'history' => [], 'question' => 'Q1', 'previous_assistant_message_id' => null],
        ], 200),
        'https://keystone.test/api/companion/asks/161' => Http::response([
            'ask' => ['id' => 161, 'ai_conversation_id' => 80, 'project_id' => 7, 'status' => 'pending', 'project_context' => 'CTX_2', 'history' => [['role' => 'user', 'content' => 'Q1']], 'question' => 'Q2', 'previous_assistant_message_id' => 160],
        ], 200),
        'https://keystone.test/api/companion/asks/162' => Http::response([
            'ask' => ['id' => 162, 'ai_conversation_id' => 80, 'project_id' => 7, 'status' => 'pending', 'project_context' => 'FRESH_CTX_AFTER_CANCEL', 'history' => [['role' => 'user', 'content' => 'Q1']], 'question' => 'Q3', 'previous_assistant_message_id' => 160],
        ], 200),
        'https://keystone.test/api/companion/asks/160/chunks' => Http::response(['appended' => 2, 'last_sequence' => 2, 'message_status' => 'pending', 'cancel_requested' => false], 201),
        'https://keystone.test/api/companion/asks/160/finish' => Http::response(['message' => ['id' => 160, 'status' => 'completed']], 200),
        'https://keystone.test/api/companion/asks/161/chunks' => Http::response(['appended' => 0, 'last_sequence' => 0, 'message_status' => 'cancelled', 'cancel_requested' => true], 200),
        'https://keystone.test/api/companion/asks/161/finish' => Http::response(['message' => ['id' => 161, 'status' => 'cancelled']], 200),
        'https://keystone.test/api/companion/asks/162/chunks' => Http::response(['appended' => 2, 'last_sequence' => 2, 'message_status' => 'pending', 'cancel_requested' => false], 201),
        'https://keystone.test/api/companion/asks/162/finish' => Http::response(['message' => ['id' => 162, 'status' => 'completed']], 200),
        'https://keystone.test/api/companion/asks/*/permissions/decisions' => Http::response(['cancel_requested' => false, 'decisions' => []], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 3])->assertExitCode(0);

    $askLog = ($this->readAskLog)();
    $started = collect($askLog)->where('event', 'started')->values();
    $prompts = collect($askLog)->where('event', 'received')->pluck('message')
        ->filter(fn (array $m): bool => ($m['method'] ?? null) === 'session/prompt')
        ->values();

    expect($started)->toHaveCount(2)
        ->and($prompts)->toHaveCount(3)
        ->and($prompts[2]['params']['prompt'][0]['text'])->toContain('FRESH_CTX_AFTER_CANCEL');

    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/161/finish' && $r['status'] === 'cancelled');
    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://keystone.test/api/companion/asks/162/finish' && $r['status'] === 'completed');
});
