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
    $this->configDir = createTempTestDir('keystone-companion-acp-cfg');
    $this->dataDir = createTempTestDir('keystone-companion-acp-data');
    $this->fakeBinDir = createTempTestDir('keystone-companion-acp-bin');
    $this->repoDir = createTempTestDir('keystone-companion-acp-repo');
    $this->logFile = $this->dataDir.'/acp-log.jsonl';

    // Initialize a real git repository with an initial commit so worktree creation works.
    (new Process(['git', 'init', '-b', 'main', $this->repoDir]))->mustRun();
    (new Process(['git', '-C', $this->repoDir, 'config', 'user.email', 'test@example.com']))->mustRun();
    (new Process(['git', '-C', $this->repoDir, 'config', 'user.name', 'Test User']))->mustRun();
    file_put_contents($this->repoDir.'/README.md', "# Demo\n");
    (new Process(['git', '-C', $this->repoDir, 'add', 'README.md']))->mustRun();
    (new Process(['git', '-C', $this->repoDir, 'commit', '-m', 'Initial commit']))->mustRun();

    $store = new ConfigStore($this->configDir, $this->dataDir);
    $store->save(new CompanionConfigData(
        server: 'https://keystone.test',
        token: 'kc_agent_run_token_12345',
        links: [7 => realpath($this->repoDir)],
    ));

    $this->app->instance(ConfigStore::class, $store);
    $this->app->instance(AgentDetector::class, new AgentDetector($this->fakeBinDir));

    $this->clock = new class implements Clock
    {
        public CarbonImmutable $current;

        public function __construct()
        {
            $this->current = CarbonImmutable::parse('2026-11-30 20:00:00');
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

    $clock = $this->clock;
    $this->app->instance(Sleeper::class, new class($clock) implements Sleeper
    {
        /** @var list<int> */
        public array $sleptSeconds = [];

        public function __construct(private readonly object $clock) {}

        public function sleep(int $seconds, ?callable $shouldStop = null): void
        {
            $this->sleptSeconds[] = $seconds;
            $this->clock->advanceSeconds($seconds);
        }

        public function sleepMilliseconds(int $milliseconds, ?callable $shouldStop = null): void
        {
            usleep(20_000);
            $this->clock->advanceMilliseconds($milliseconds);
        }
    });
});

afterEach(function (): void {
    removeTempTestDir($this->configDir ?? null);
    removeTempTestDir($this->dataDir ?? null);
    removeTempTestDir($this->fakeBinDir ?? null);
    removeTempTestDir($this->repoDir ?? null);
});

function installFakeAgyBinary(string $binDir, string $scenario, string $logFile, ?string $touchFile = null): void
{
    $fixture = realpath(__DIR__.'/../Fixtures/fake-acp-agent.php');
    $php = PHP_BINARY;
    $touchEnv = $touchFile !== null ? 'FAKE_ACP_TOUCH_FILE='.escapeshellarg($touchFile).' ' : '';

    $script = "#!/bin/sh\n"
        ."if [ \"\$1\" = \"--version\" ]; then\n"
        ."  echo 'antigravity-cli 1.5.20'\n"
        ."  exit 0\n"
        ."fi\n"
        .'FAKE_ACP_SCENARIO='.escapeshellarg($scenario).' '
        .'FAKE_ACP_LOG='.escapeshellarg($logFile).' '
        .$touchEnv
        .'exec '.escapeshellarg($php).' '.escapeshellarg((string) $fixture)." \"\$@\"\n";

    $path = $binDir.'/agy';
    file_put_contents($path, $script);
    chmod($path, 0755);
}

function readAcpLog(string $logFile): array
{
    if (! is_file($logFile)) {
        return [];
    }

    $lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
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
}

it('creates an external worktree, sends initialize/new/set_mode/prompt, and commits and finishes on success', function (): void {
    installFakeAgyBinary($this->fakeBinDir, 'success', $this->logFile, 'feature.txt');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 101, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 55], 'status' => 'pending'],
                ],
            ], 200)
            ->push(['heartbeat_interval' => 15, 'jobs' => []], 200),
        'https://keystone.test/api/companion/jobs/101/claim' => Http::response([
            'job' => ['id' => 101, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 55], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/55' => Http::response([
            'run' => [
                'id' => 55,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-55',
                'prompt' => "Build feature\n\nWrite feature.txt",
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/55/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/55/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/55/finish' => Http::response([
            'run' => ['id' => 55, 'status' => 'completed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/101/complete' => Http::response([
            'job' => ['id' => 101, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])
        ->expectsOutputToContain('keystone/run-55')
        ->assertExitCode(0);

    $expectedWorktree = $this->dataDir.'/worktrees/run-55';
    expect(is_dir($expectedWorktree))->toBeTrue()
        ->and(str_starts_with($expectedWorktree, $this->repoDir))->toBeFalse()
        ->and(is_file($this->repoDir.'/feature.txt'))->toBeFalse()
        ->and(is_file($expectedWorktree.'/feature.txt'))->toBeTrue();

    $logEntries = readAcpLog($this->logFile);
    $started = collect($logEntries)->firstWhere('event', 'started');
    $receivedMethods = collect($logEntries)
        ->where('event', 'received')
        ->pluck('message.method')
        ->filter()
        ->values()
        ->all();

    expect($started['argv'])->toBe(['acp', '--disable-telemetry'])
        ->and($started['argv'])->not->toContain('--dangerously-skip-permissions')
        ->and(realpath($started['cwd']))->toBe(realpath($expectedWorktree))
        ->and($receivedMethods)->toBe(['initialize', 'session/new', 'session/set_mode', 'session/prompt']);

    $setModeMessage = collect($logEntries)
        ->where('event', 'received')
        ->first(fn (array $entry): bool => ($entry['message']['method'] ?? null) === 'session/set_mode');

    expect($setModeMessage['message']['params']['modeId'])->toBe('accept-edits');

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/runs/55/finish'
            && $request['status'] === 'completed'
            && $request['stop_reason'] === 'end_turn'
            && $request['diff_stat']['files'] === 1
            && $request['diff_stat']['insertions'] === 1
            && str_contains((string) $request['diff'], 'feature.txt');
    });
});

it('fails the run if session/set_mode returns an error', function (): void {
    installFakeAgyBinary($this->fakeBinDir, 'set_mode_error', $this->logFile);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response([
            'heartbeat_interval' => 15,
            'jobs' => [
                ['id' => 102, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 56], 'status' => 'pending'],
            ],
        ], 200),
        'https://keystone.test/api/companion/jobs/102/claim' => Http::response([
            'job' => ['id' => 102, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 56], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/56' => Http::response([
            'run' => [
                'id' => 56,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-56',
                'prompt' => 'Do work',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/56/finish' => Http::response([
            'run' => ['id' => 56, 'status' => 'failed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/102/fail' => Http::response([
            'job' => ['id' => 102, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $receivedMethods = collect(readAcpLog($this->logFile))
        ->where('event', 'received')
        ->pluck('message.method')
        ->filter()
        ->values()
        ->all();

    expect($receivedMethods)->toBe(['initialize', 'session/new', 'session/set_mode']);

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/runs/56/finish'
            && $request['status'] === 'failed'
            && str_contains((string) $request['failure_reason'], 'accept-edits');
    });
});

it('maps session/update events, keeps strictly increasing sequences, truncates oversized payloads, and retries batches after transient errors', function (): void {
    installFakeAgyBinary($this->fakeBinDir, 'events_and_oversized', $this->logFile);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response([
            'heartbeat_interval' => 15,
            'jobs' => [
                ['id' => 103, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 57], 'status' => 'pending'],
            ],
        ], 200),
        'https://keystone.test/api/companion/jobs/103/claim' => Http::response([
            'job' => ['id' => 103, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 57], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/57' => Http::response([
            'run' => [
                'id' => 57,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-57',
                'prompt' => 'Inspect events',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/57/events' => Http::sequence()
            ->push(['message' => 'Temporary outage'], 500)
            ->push(['appended' => 6, 'last_sequence' => 6, 'run_status' => 'running'], 201),
        'https://keystone.test/api/companion/runs/57/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/57/finish' => Http::response([
            'run' => ['id' => 57, 'status' => 'completed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/103/complete' => Http::response([
            'job' => ['id' => 103, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $eventRequests = collect(Http::recorded())
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/57/events')
        ->values();

    expect($eventRequests)->toHaveCount(2);

    $retriedEvents = $eventRequests->last()['events'];
    expect(array_column($retriedEvents, 'type'))->toBe([
        'session_info',
        'thought',
        'tool_call',
        'tool_call_update',
        'message',
        'usage',
    ])
        ->and(array_column($retriedEvents, 'sequence'))->toBe([1, 2, 3, 4, 5, 6]);

    $oversizedEvent = $retriedEvents[4];
    expect($oversizedEvent['payload']['truncated'] ?? false)->toBeTrue()
        ->and(strlen(json_encode($oversizedEvent['payload'], JSON_THROW_ON_ERROR)))->toBeLessThanOrEqual(32768);

    // No changes were written in the worktree, so diff should be empty and no commit created.
    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/runs/57/finish'
            && $request['status'] === 'completed'
            && $request['diff_stat'] === ['files' => 0, 'insertions' => 0, 'deletions' => 0]
            && $request['diff'] === '';
    });
});

it('finishes as failed when the agent crashes during prompt execution', function (): void {
    installFakeAgyBinary($this->fakeBinDir, 'crash_during_prompt', $this->logFile);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response([
            'heartbeat_interval' => 15,
            'jobs' => [
                ['id' => 104, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 58], 'status' => 'pending'],
            ],
        ], 200),
        'https://keystone.test/api/companion/jobs/104/claim' => Http::response([
            'job' => ['id' => 104, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 58], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/58' => Http::response([
            'run' => [
                'id' => 58,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-58',
                'prompt' => 'Crash test',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/58/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/58/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/58/finish' => Http::response([
            'run' => ['id' => 58, 'status' => 'failed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/104/fail' => Http::response([
            'job' => ['id' => 104, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/runs/58/finish'
            && $request['status'] === 'failed'
            && filled($request['failure_reason']);
    });
});

it('fails pre-launch when an unsupported agent is requested without spawning a process', function (): void {
    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response([
            'heartbeat_interval' => 15,
            'jobs' => [
                ['id' => 105, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 59], 'status' => 'pending'],
            ],
        ], 200),
        'https://keystone.test/api/companion/jobs/105/claim' => Http::response([
            'job' => ['id' => 105, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 59], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/59' => Http::response([
            'run' => [
                'id' => 59,
                'agent' => 'claude-code',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-59',
                'prompt' => 'Unsupported',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/59/finish' => Http::response([
            'run' => ['id' => 59, 'status' => 'failed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/105/fail' => Http::response([
            'job' => ['id' => 105, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/runs/59/finish'
            && $request['status'] === 'failed'
            && str_contains((string) $request['failure_reason'], 'Unsupported agent');
    });
});

it('keeps sending heartbeats while an agent run is active and still handles Ping jobs', function (): void {
    installFakeAgyBinary($this->fakeBinDir, 'slow_heartbeat', $this->logFile);

    // Override sleeper so each pump tick advances simulated clock by 2000ms (with 20ms real usleep),
    // ensuring >15s of simulated time passes while slow_heartbeat runs for 200ms real time!
    $clock = $this->clock;
    $this->app->instance(Sleeper::class, new class($clock) implements Sleeper
    {
        public function __construct(private readonly object $clock) {}

        public function sleep(int $seconds, ?callable $shouldStop = null): void
        {
            $this->clock->advanceSeconds($seconds);
        }

        public function sleepMilliseconds(int $milliseconds, ?callable $shouldStop = null): void
        {
            usleep(20_000);
            $this->clock->advanceSeconds(3);
        }
    });

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 100, 'type' => 'ping', 'payload' => ['device_id' => 1], 'status' => 'pending'],
                    ['id' => 106, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 60], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/100/claim' => Http::response([
            'job' => ['id' => 100, 'type' => 'ping', 'payload' => ['device_id' => 1], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/100/complete' => Http::response([
            'job' => ['id' => 100, 'status' => 'completed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/106/claim' => Http::response([
            'job' => ['id' => 106, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 60], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/60' => Http::response([
            'run' => [
                'id' => 60,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-60',
                'prompt' => 'Slow run',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/60/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/60/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/60/finish' => Http::response([
            'run' => ['id' => 60, 'status' => 'completed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/106/complete' => Http::response([
            'job' => ['id' => 106, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $heartbeatRequests = collect(Http::recorded())
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/heartbeat');

    expect($heartbeatRequests->count())->toBeGreaterThanOrEqual(2);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/100/complete');
});
