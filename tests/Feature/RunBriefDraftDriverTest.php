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
    $this->configDir = createTempTestDir('keystone-companion-brief-cfg');
    $this->dataDir = createTempTestDir('keystone-companion-brief-data');
    $this->fakeBinDir = createTempTestDir('keystone-companion-brief-bin');
    $this->logFile = $this->dataDir.'/acp-log.jsonl';

    $store = new ConfigStore($this->configDir, $this->dataDir);
    $store->save(new CompanionConfigData(
        server: 'https://keystone.test',
        token: 'kc_brief_device_token_12345',
        links: [],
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

        public function advanceSeconds(int $seconds): void
        {
            $this->current = $this->current->addSeconds($seconds);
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
            $this->testCase->clock->advanceSeconds(2);
        }
    });

    $this->installAgent = function (string $scenario, string $binaryName = 'agy'): void {
        $fixture = realpath(__DIR__.'/../Fixtures/fake-acp-agent.php');

        $script = "#!/bin/sh\n"
            ."if [ \"\$1\" = \"--version\" ]; then\n"
            ."  echo 'antigravity-cli 1.5.20'\n"
            ."  exit 0\n"
            ."fi\n"
            .'FAKE_ACP_SCENARIO='.escapeshellarg($scenario).' '
            .'FAKE_ACP_LOG='.escapeshellarg($this->logFile).' '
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
            ->filter(fn (array $entry): bool => str_contains((string) ($entry['cwd'] ?? ''), 'keystone-model-probe-'))
            ->pluck('pid')
            ->all();

        return collect($entries)
            ->reject(fn (array $entry): bool => in_array($entry['pid'] ?? null, $probePids, true))
            ->values()
            ->all();
    };

    $this->briefJob = function (array $payload, int $jobId = 901): array {
        return ['id' => $jobId, 'type' => 'run_brief_draft', 'payload' => $payload, 'status' => 'pending'];
    };

    $this->briefHttp = function (array $job, mixed $finishResponse, ?array $askFakes = null): array {
        $claimed = array_merge($job, ['status' => 'claimed']);

        return array_merge([
            'https://keystone.test/api/companion/heartbeat' => Http::sequence()
                ->push(['heartbeat_interval' => 15, 'jobs' => [$job]], 200)
                ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
            "https://keystone.test/api/companion/jobs/{$job['id']}/claim" => Http::response(['job' => $claimed], 200),
            "https://keystone.test/api/companion/run-briefs/{$job['payload']['run_brief_id']}/finish" => $finishResponse,
        ], $askFakes ?? []);
    };

    $this->briefMessages = [
        ['role' => 'system', 'content' => 'SYSTEM BRIEF INSTRUCTIONS'],
        ['role' => 'user', 'content' => 'USER BRIEF CONTEXT AND TASK'],
    ];

    $this->finishRequests = function (): array {
        return collect(Http::recorded())
            ->map(fn (array $pair): Request => $pair[0])
            ->filter(fn (Request $request): bool => str_contains($request->url(), '/run-briefs/91/finish'))
            ->values()
            ->all();
    };
});

afterEach(function (): void {
    removeTempTestDir($this->configDir ?? null);
    removeTempTestDir($this->dataDir ?? null);
    removeTempTestDir($this->fakeBinDir ?? null);
});

it('claims a run_brief_draft job and sends its messages in order as one prompt to the agent', function (): void {
    ($this->installAgent)('ask_success');

    $job = ($this->briefJob)(['run_brief_id' => 91, 'messages' => $this->briefMessages]);
    Http::fake(($this->briefHttp)($job, Http::response(['run_brief' => ['id' => 91, 'status' => 'completed']], 200)));

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/901/claim');

    $received = collect(($this->readLog)())->where('event', 'received')->pluck('message');
    $prompt = $received->first(fn (array $message): bool => ($message['method'] ?? null) === 'session/prompt');
    $promptText = $prompt['params']['prompt'][0]['text'] ?? '';

    expect($received->pluck('method')->filter()->values()->all())->toBe([
        'initialize',
        'session/new',
        'session/set_mode',
        'session/prompt',
    ])->and(strpos($promptText, 'SYSTEM BRIEF INSTRUCTIONS'))->toBeLessThan(strpos($promptText, 'USER BRIEF CONTEXT AND TASK'));
});

it('posts the trimmed agent text as a completed draft finish with no sources', function (): void {
    ($this->installAgent)('ask_success');

    $job = ($this->briefJob)(['run_brief_id' => 91, 'messages' => $this->briefMessages]);
    Http::fake(($this->briefHttp)($job, Http::response(['run_brief' => ['id' => 91, 'status' => 'completed']], 200)));

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $finishes = ($this->finishRequests)();

    expect($finishes)->toHaveCount(1)
        ->and($finishes[0]->method())->toBe('POST')
        ->and($finishes[0]['status'])->toBe('completed')
        ->and($finishes[0]['content'])->toBe('The README says Demo.')
        ->and($finishes[0]['sources'])->toBe([]);
});

it('posts failed with the agent returned no text reason when the agent reply is empty', function (): void {
    ($this->installAgent)('ask_empty_twice');

    $job = ($this->briefJob)(['run_brief_id' => 91, 'messages' => $this->briefMessages]);
    Http::fake(($this->briefHttp)($job, Http::response(['run_brief' => ['id' => 91, 'status' => 'failed']], 200)));

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $finishes = ($this->finishRequests)();

    expect($finishes)->toHaveCount(1)
        ->and($finishes[0]['status'])->toBe('failed')
        ->and($finishes[0]['failure_reason'])->toBe('The agent returned no text.');
});

it('posts failed with a short reason and no stack trace when the agent binary cannot start', function (): void {
    $job = ($this->briefJob)(['run_brief_id' => 91, 'messages' => $this->briefMessages]);
    Http::fake(($this->briefHttp)($job, Http::response(['run_brief' => ['id' => 91, 'status' => 'failed']], 200)));

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $finishes = ($this->finishRequests)();

    expect($finishes)->toHaveCount(1)
        ->and($finishes[0]['status'])->toBe('failed')
        ->and($finishes[0]['failure_reason'])->toBe('Antigravity CLI binary was not found on PATH.')
        ->and($finishes[0]['failure_reason'])->not->toContain('#0');
});

it('denies a permission request made during the brief and never approves it', function (): void {
    ($this->installAgent)('permission');

    $job = ($this->briefJob)(['run_brief_id' => 91, 'messages' => $this->briefMessages]);
    Http::fake(($this->briefHttp)($job, Http::response(['run_brief' => ['id' => 91, 'status' => 'completed']], 200)));

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $permissionReply = collect(($this->readLog)())
        ->where('event', 'received')
        ->pluck('message')
        ->first(fn (array $message): bool => ($message['id'] ?? null) === 'perm-req-1' && ! isset($message['method']));

    expect($permissionReply['result']['outcome']['optionId'] ?? null)->toBe('deny')
        ->and($permissionReply['result']['outcome']['outcome'] ?? null)->toBe('selected');
});

it('treats a 404 on finish as closed by the server and drops the job without crashing', function (): void {
    ($this->installAgent)('ask_success');

    $job = ($this->briefJob)(['run_brief_id' => 91, 'messages' => $this->briefMessages]);
    Http::fake(($this->briefHttp)($job, Http::response(['message' => 'Not found'], 404)));

    $this->artisan('run', ['--max-cycles' => 1])
        ->expectsOutputToContain('was closed on Keystone')
        ->assertExitCode(0);

    expect(($this->finishRequests)())->toHaveCount(1);
});

it('uses Antigravity when the run_brief_draft payload has no agent', function (): void {
    ($this->installAgent)('ask_success');

    $job = ($this->briefJob)(['run_brief_id' => 91, 'messages' => $this->briefMessages]);
    Http::fake(($this->briefHttp)($job, Http::response(['run_brief' => ['id' => 91, 'status' => 'completed']], 200)));

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $started = collect(($this->readLog)())->firstWhere('event', 'started');
    $setMode = collect(($this->readLog)())
        ->where('event', 'received')
        ->pluck('message')
        ->first(fn (array $message): bool => ($message['method'] ?? null) === 'session/set_mode');

    expect($started['argv'])->toBe(['acp', '--disable-telemetry'])
        ->and($setMode['params']['modeId'])->toBe('plan');
});

it('keeps completing an ask_agent job the same way when the run_brief_draft type is also supported', function (): void {
    ($this->installAgent)('ask_success');

    $repoDir = createTempTestDir('keystone-companion-brief-repo');
    (new Process(['git', 'init', '-b', 'main', $repoDir]))->mustRun();
    (new Process(['git', '-C', $repoDir, 'config', 'user.email', 'test@example.com']))->mustRun();
    (new Process(['git', '-C', $repoDir, 'config', 'user.name', 'Test User']))->mustRun();
    file_put_contents($repoDir.'/README.md', "# Demo\n");
    (new Process(['git', '-C', $repoDir, 'add', '.']))->mustRun();
    (new Process(['git', '-C', $repoDir, 'commit', '-m', 'Initial commit']))->mustRun();

    $this->app->make(ConfigStore::class)->save(new CompanionConfigData(
        server: 'https://keystone.test',
        token: 'kc_brief_device_token_12345',
        links: [7 => realpath($repoDir)],
    ));

    $askJob = ['id' => 301, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 81], 'status' => 'pending'];

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push(['heartbeat_interval' => 15, 'jobs' => [$askJob]], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/301/claim' => Http::response([
            'job' => $askJob + ['status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/asks/81' => Http::response([
            'ask' => [
                'id' => 81,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => '',
                'history' => [],
                'question' => 'What does README.md say?',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/81/chunks' => Http::response(['appended' => 2, 'last_sequence' => 2, 'message_status' => 'pending'], 201),
        'https://keystone.test/api/companion/asks/81/permissions/decisions' => Http::response(['cancel_requested' => false, 'decisions' => []], 200),
        'https://keystone.test/api/companion/asks/81/finish' => Http::response(['message' => ['id' => 81, 'status' => 'completed']], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/asks/81/finish'
        && $request['status'] === 'completed');

    removeTempTestDir($repoDir);
});

it('treats a 200 finish with a non-draft status as already closed, logs it, and sends no retry', function (): void {
    ($this->installAgent)('ask_success');

    $job = ($this->briefJob)(['run_brief_id' => 91, 'messages' => $this->briefMessages]);
    Http::fake(($this->briefHttp)($job, Http::response(['run_brief' => ['id' => 91, 'status' => 'confirmed']], 200)));

    $this->artisan('run', ['--max-cycles' => 1])
        ->expectsOutputToContain('was already confirmed')
        ->assertExitCode(0);

    expect(($this->finishRequests)())->toHaveCount(1);
});

it('posts failed with a timeout reason and stops the agent when the brief passes 100 seconds', function (): void {
    ($this->installAgent)('ask_stream');

    $job = ($this->briefJob)(['run_brief_id' => 91, 'messages' => $this->briefMessages]);
    Http::fake(($this->briefHttp)($job, Http::response(['run_brief' => ['id' => 91, 'status' => 'failed']], 200)));

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $finishes = ($this->finishRequests)();

    expect($finishes)->toHaveCount(1)
        ->and($finishes[0]['status'])->toBe('failed')
        ->and($finishes[0]['failure_reason'])->toBe('The local agent timed out before finishing the brief.');
});
