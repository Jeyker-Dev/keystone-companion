<?php

use App\Contracts\Clock;
use App\Contracts\Sleeper;
use App\Data\CompanionConfigData;
use App\Data\RunWaitingData;
use App\Services\ActiveAgentRun;
use App\Services\AgentDetector;
use App\Services\ConfigStore;
use App\Services\KeystoneClient;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\AssertionFailedError;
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
    $testCase = $this;
    $this->app->instance(Sleeper::class, new class($clock, $testCase) implements Sleeper
    {
        /** @var list<int> */
        public array $sleptSeconds = [];

        public function __construct(
            private readonly object $clock,
            private readonly object $testCase,
        ) {}

        public function sleep(int $seconds, ?callable $shouldStop = null): void
        {
            $this->sleptSeconds[] = $seconds;
            $this->clock->advanceSeconds($seconds);
        }

        public function sleepMilliseconds(int $milliseconds, ?callable $shouldStop = null): void
        {
            usleep(20_000);
            if (is_callable($this->testCase->sleepMillisecondsCallback ?? null)) {
                ($this->testCase->sleepMillisecondsCallback)($milliseconds);

                return;
            }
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

function installFakeAgyBinary(
    string $binDir,
    string $scenario,
    string $logFile,
    ?string $touchFile = null,
    ?string $finishFile = null,
    ?string $exitFile = null,
    bool $loadSession = false,
    bool $replayOnLoad = false,
    ?string $stopReason = null,
): void {
    $fixture = realpath(__DIR__.'/../Fixtures/fake-acp-agent.php');
    $php = PHP_BINARY;
    $touchEnv = $touchFile !== null ? 'FAKE_ACP_TOUCH_FILE='.escapeshellarg($touchFile).' ' : '';
    $finishEnv = $finishFile !== null ? 'FAKE_ACP_FINISH_FILE='.escapeshellarg($finishFile).' ' : '';
    $exitEnv = $exitFile !== null ? 'FAKE_ACP_EXIT_FILE='.escapeshellarg($exitFile).' ' : '';
    $loadSessionEnv = $loadSession ? 'FAKE_ACP_LOAD_SESSION=1 ' : '';
    $replayEnv = $replayOnLoad ? 'FAKE_ACP_REPLAY_ON_LOAD=1 ' : '';
    $stopReasonEnv = $stopReason !== null ? 'FAKE_ACP_STOP_REASON='.escapeshellarg($stopReason).' ' : '';

    $script = "#!/bin/sh\n"
        ."if [ \"\$1\" = \"--version\" ]; then\n"
        ."  echo 'antigravity-cli 1.5.20'\n"
        ."  exit 0\n"
        ."fi\n"
        .'FAKE_ACP_SCENARIO='.escapeshellarg($scenario).' '
        .'FAKE_ACP_LOG='.escapeshellarg($logFile).' '
        .$touchEnv
        .$finishEnv
        .$exitEnv
        .$loadSessionEnv
        .$replayEnv
        .$stopReasonEnv
        .'exec '.escapeshellarg($php).' '.escapeshellarg((string) $fixture)." \"\$@\"\n";

    $path = $binDir.'/agy';
    file_put_contents($path, $script);
    chmod($path, 0755);
}

function installFakeOpenCodeBinary(
    string $binDir,
    string $scenario,
    string $logFile,
    ?string $setModeErrorMode = null,
): void {
    $fixture = realpath(__DIR__.'/../Fixtures/fake-acp-agent.php');
    $php = PHP_BINARY;
    $setModeErrorEnv = $setModeErrorMode !== null
        ? 'FAKE_ACP_SET_MODE_ERROR_MODE='.escapeshellarg($setModeErrorMode).' '
        : '';

    $script = "#!/bin/sh\n"
        ."if [ \"\$1\" = \"--version\" ]; then\n"
        ."  echo '1.19.6'\n"
        ."  exit 0\n"
        ."fi\n"
        .'FAKE_ACP_SCENARIO='.escapeshellarg($scenario).' '
        .'FAKE_ACP_LOG='.escapeshellarg($logFile).' '
        .$setModeErrorEnv
        .'exec '.escapeshellarg($php).' '.escapeshellarg((string) $fixture)." \"\$@\"\n";

    $path = $binDir.'/opencode';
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

it('creates an external worktree, sends initialize/new/set_mode/prompt, enters waiting on end_turn, and commits and finishes on cancel', function (): void {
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
        'https://keystone.test/api/companion/runs/55/waiting' => Http::response([
            'run' => ['id' => 55, 'status' => 'waiting_for_user', 'waiting_since' => '2026-11-30T20:00:01+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/55/replies' => Http::response([
            'cancel_requested' => true,
            'replies' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/55/finish' => Http::response([
            'run' => ['id' => 55, 'status' => 'cancelled'],
        ], 200),
        'https://keystone.test/api/companion/jobs/101/fail' => Http::response([
            'job' => ['id' => 101, 'status' => 'failed'],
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

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/55/waiting');

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/runs/55/finish'
            && $request['status'] === 'cancelled'
            && $request['contract_version'] === 2
            && $request['criteria_evidence'] === []
            && $request['stop_reason'] === 'cancelled'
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
        'https://keystone.test/api/companion/runs/57/waiting' => Http::response([
            'run' => ['id' => 57, 'status' => 'waiting_for_user', 'waiting_since' => '2026-11-30T20:00:01+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/57/replies' => Http::response([
            'cancel_requested' => true,
            'replies' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/57/finish' => Http::response([
            'run' => ['id' => 57, 'status' => 'cancelled'],
        ], 200),
        'https://keystone.test/api/companion/jobs/103/fail' => Http::response([
            'job' => ['id' => 103, 'status' => 'failed'],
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
            && $request['status'] === 'cancelled'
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
                'agent' => 'gemini-cli',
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
        'https://keystone.test/api/companion/runs/60/waiting' => Http::response([
            'run' => ['id' => 60, 'status' => 'waiting_for_user', 'waiting_since' => '2026-11-30T20:00:01+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/60/replies' => Http::response([
            'message' => 'Closed.',
        ], 404),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $heartbeatRequests = collect(Http::recorded())
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/heartbeat');

    expect($heartbeatRequests->count())->toBeGreaterThanOrEqual(2);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/100/complete');
});

it('calls markRunWaiting and does not call finishRun when a non-cancelled turn ends with end_turn', function (): void {
    installFakeAgyBinary($this->fakeBinDir, 'success', $this->logFile);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 110, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 701], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/110/claim' => Http::response([
            'job' => ['id' => 110, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 701], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/701' => Http::response([
            'run' => [
                'id' => 701,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-701',
                'prompt' => 'Wait after end_turn',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/701/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/701/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/701/waiting' => Http::response([
            'run' => ['id' => 701, 'status' => 'waiting_for_user', 'waiting_since' => '2026-11-30T20:00:01+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/701/replies' => Http::response([
            'message' => 'Agent run not found.',
        ], 404),
        'https://keystone.test/api/companion/runs/701/finish' => Http::response([
            'run' => ['id' => 701, 'status' => 'completed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/110/complete' => Http::response([
            'job' => ['id' => 110, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/701/waiting');
    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/701/finish');
});

it('still finishes the run as cancelled on a cancelled turn outcome', function (): void {
    installFakeAgyBinary($this->fakeBinDir, 'slow_cancel', $this->logFile);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 111, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 702], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/111/claim' => Http::response([
            'job' => ['id' => 111, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 702], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/702' => Http::response([
            'run' => [
                'id' => 702,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-702',
                'prompt' => 'Cancel this turn',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/702/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/702/permissions/decisions' => Http::response([
            'cancel_requested' => true,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/702/finish' => Http::response([
            'run' => ['id' => 702, 'status' => 'cancelled'],
        ], 200),
        'https://keystone.test/api/companion/jobs/111/fail' => Http::response([
            'job' => ['id' => 111, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/702/finish'
        && $request['status'] === 'cancelled'
        && $request['stop_reason'] === 'cancelled');
    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/702/waiting');
});

it('sends exactly the reply body with sendFollowUpPrompt when a waiting run fetches one reply and leaves the run open', function (): void {
    installFakeAgyBinary($this->fakeBinDir, 'success', $this->logFile);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 112, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 703], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/112/claim' => Http::response([
            'job' => ['id' => 112, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 703], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/703' => Http::response([
            'run' => [
                'id' => 703,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-703',
                'prompt' => 'Initial task',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/703/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/703/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/703/waiting' => Http::response([
            'run' => ['id' => 703, 'status' => 'waiting_for_user', 'waiting_since' => '2026-11-30T20:00:01+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/703/replies' => Http::sequence()
            ->push([
                'cancel_requested' => false,
                'replies' => [
                    ['id' => 10, 'body' => 'Please also update the README', 'created_at' => '2026-11-30T20:00:02+00:00'],
                ],
            ], 200)
            ->push(['message' => 'Agent run not found.'], 404),
        'https://keystone.test/api/companion/runs/703/finish' => Http::response([
            'run' => ['id' => 703, 'status' => 'completed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/112/complete' => Http::response([
            'job' => ['id' => 112, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $logEntries = readAcpLog($this->logFile);
    $startedCount = collect($logEntries)->where('event', 'started')->count();
    $prompts = collect($logEntries)
        ->where('event', 'received')
        ->pluck('message')
        ->filter(fn (array $m): bool => ($m['method'] ?? null) === 'session/prompt')
        ->values();

    expect($startedCount)->toBe(1)
        ->and($prompts)->toHaveCount(2)
        ->and($prompts[0]['params']['prompt'][0]['text'])->toBe('Initial task')
        ->and($prompts[1]['params']['prompt'][0]['text'])->toBe('Please also update the README');

    $waitingCount = collect(Http::recorded())
        ->filter(fn (array $pair): bool => $pair[0]->url() === 'https://keystone.test/api/companion/runs/703/waiting')
        ->count();

    expect($waitingCount)->toBe(2);
    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/703/finish');
});

it('delivers two replies from one fetch one at a time in order, waiting for the previous turn to end', function (): void {
    $finishFile = $this->dataDir.'/finish-turn2.flag';
    installFakeAgyBinary($this->fakeBinDir, 'wait_file_on_second_prompt', $this->logFile, finishFile: $finishFile);

    $sawSecondPromptAt = null;
    $thirdPromptSeenBeforeFinish = false;

    $this->sleepMillisecondsCallback = function (int $milliseconds) use (&$sawSecondPromptAt, &$thirdPromptSeenBeforeFinish, $finishFile): void {
        $this->clock->advanceMilliseconds($milliseconds);

        $prompts = collect(readAcpLog($this->logFile))
            ->where('event', 'received')
            ->pluck('message')
            ->filter(fn (array $m): bool => ($m['method'] ?? null) === 'session/prompt')
            ->values();

        if ($prompts->count() >= 2 && $sawSecondPromptAt === null) {
            $sawSecondPromptAt = $this->clock->now();
        }

        if ($sawSecondPromptAt !== null && ! is_file($finishFile)) {
            if ($prompts->count() >= 3) {
                $thirdPromptSeenBeforeFinish = true;
            }

            if ($sawSecondPromptAt->diffInMilliseconds($this->clock->now()) >= 500) {
                touch($finishFile);
            }
        }
    };

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 113, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 704], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/113/claim' => Http::response([
            'job' => ['id' => 113, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 704], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/704' => Http::response([
            'run' => [
                'id' => 704,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-704',
                'prompt' => 'Turn one prompt',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/704/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/704/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/704/waiting' => Http::response([
            'run' => ['id' => 704, 'status' => 'waiting_for_user', 'waiting_since' => '2026-11-30T20:00:01+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/704/replies' => Http::sequence()
            ->push([
                'cancel_requested' => false,
                'replies' => [
                    ['id' => 21, 'body' => 'First reply', 'created_at' => '2026-11-30T20:00:02+00:00'],
                    ['id' => 22, 'body' => 'Second reply', 'created_at' => '2026-11-30T20:00:03+00:00'],
                ],
            ], 200)
            ->push(['message' => 'Agent run not found.'], 404),
        'https://keystone.test/api/companion/runs/704/finish' => Http::response([
            'run' => ['id' => 704, 'status' => 'completed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/113/complete' => Http::response([
            'job' => ['id' => 113, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $prompts = collect(readAcpLog($this->logFile))
        ->where('event', 'received')
        ->pluck('message')
        ->filter(fn (array $m): bool => ($m['method'] ?? null) === 'session/prompt')
        ->map(fn (array $m): string => $m['params']['prompt'][0]['text'])
        ->values()
        ->all();

    $waitingCount = collect(Http::recorded())
        ->filter(fn (array $pair): bool => $pair[0]->url() === 'https://keystone.test/api/companion/runs/704/waiting')
        ->count();

    expect($thirdPromptSeenBeforeFinish)->toBeFalse()
        ->and($prompts)->toBe(['Turn one prompt', 'First reply', 'Second reply'])
        ->and($waitingCount)->toBe(2);
});

it('starts cancellation when cancel_requested is true in the replies response', function (): void {
    installFakeAgyBinary($this->fakeBinDir, 'success', $this->logFile);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 114, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 705], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/114/claim' => Http::response([
            'job' => ['id' => 114, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 705], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/705' => Http::response([
            'run' => [
                'id' => 705,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-705',
                'prompt' => 'Cancel while waiting',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/705/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/705/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/705/waiting' => Http::response([
            'run' => ['id' => 705, 'status' => 'waiting_for_user', 'waiting_since' => '2026-11-30T20:00:01+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/705/replies' => Http::response([
            'cancel_requested' => true,
            'replies' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/705/finish' => Http::response([
            'run' => ['id' => 705, 'status' => 'cancelled'],
        ], 200),
        'https://keystone.test/api/companion/jobs/114/fail' => Http::response([
            'job' => ['id' => 114, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/705/finish'
        && $request['status'] === 'cancelled'
        && $request['stop_reason'] === 'cancelled');
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/114/fail');
});

it('stops the ACP process and does not post finish when replies returns 404 or 409', function (int $statusCode): void {
    installFakeAgyBinary($this->fakeBinDir, 'success', $this->logFile);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 115, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 706], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/115/claim' => Http::response([
            'job' => ['id' => 115, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 706], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/706' => Http::response([
            'run' => [
                'id' => 706,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-706',
                'prompt' => 'Closed on server',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/706/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/706/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/706/waiting' => Http::response([
            'run' => ['id' => 706, 'status' => 'waiting_for_user', 'waiting_since' => '2026-11-30T20:00:01+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/706/replies' => Http::response([
            'message' => 'Already closed.',
        ], $statusCode),
        'https://keystone.test/api/companion/runs/706/finish' => Http::response([
            'run' => ['id' => 706, 'status' => 'completed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/115/complete' => Http::response([
            'job' => ['id' => 115, 'status' => 'completed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/115/fail' => Http::response([
            'job' => ['id' => 115, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/706/waiting');
    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/706/finish');
    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/115/complete');
    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/115/fail');
})->with([
    'not found' => [404],
    'conflict' => [409],
]);

it('retries a transient error on the replies call on the next poll without failing the run', function (): void {
    installFakeAgyBinary($this->fakeBinDir, 'success', $this->logFile);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 116, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 707], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/116/claim' => Http::response([
            'job' => ['id' => 116, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 707], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/707' => Http::response([
            'run' => [
                'id' => 707,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-707',
                'prompt' => 'Transient replies retry',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/707/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/707/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/707/waiting' => Http::response([
            'run' => ['id' => 707, 'status' => 'waiting_for_user', 'waiting_since' => '2026-11-30T20:00:01+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/707/replies' => Http::sequence()
            ->push(['message' => 'Temporary outage'], 500)
            ->push([
                'cancel_requested' => false,
                'replies' => [
                    ['id' => 31, 'body' => 'Recovered after transient error', 'created_at' => '2026-11-30T20:00:04+00:00'],
                ],
            ], 200)
            ->push(['message' => 'Closed.'], 404),
        'https://keystone.test/api/companion/runs/707/finish' => Http::response([
            'run' => ['id' => 707, 'status' => 'completed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/116/complete' => Http::response([
            'job' => ['id' => 116, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $repliesCalls = collect(Http::recorded())
        ->filter(fn (array $pair): bool => $pair[0]->url() === 'https://keystone.test/api/companion/runs/707/replies')
        ->count();

    $prompts = collect(readAcpLog($this->logFile))
        ->where('event', 'received')
        ->pluck('message')
        ->filter(fn (array $m): bool => ($m['method'] ?? null) === 'session/prompt')
        ->map(fn (array $m): string => $m['params']['prompt'][0]['text'])
        ->values()
        ->all();

    expect($repliesCalls)->toBe(3)
        ->and($prompts)->toBe(['Transient replies retry', 'Recovered after transient error']);

    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/707/finish');
});

it('finishes as failed with a clear reason when the ACP process exits while waiting and loadSession is not advertised', function (): void {
    $exitFile = $this->dataDir.'/exit-while-waiting.flag';
    installFakeAgyBinary($this->fakeBinDir, 'success', $this->logFile, exitFile: $exitFile);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 117, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 708], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/117/claim' => Http::response([
            'job' => ['id' => 117, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 708], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/708' => Http::response([
            'run' => [
                'id' => 708,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-708',
                'prompt' => 'Exit while waiting',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/708/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/708/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/708/waiting' => function () use ($exitFile) {
            touch($exitFile);

            return Http::response([
                'run' => ['id' => 708, 'status' => 'waiting_for_user', 'waiting_since' => '2026-11-30T20:00:01+00:00'],
            ], 200);
        },
        'https://keystone.test/api/companion/runs/708/finish' => Http::response([
            'run' => ['id' => 708, 'status' => 'failed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/117/fail' => Http::response([
            'job' => ['id' => 117, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/708/finish'
        && $request['status'] === 'failed'
        && $request['failure_reason'] === ActiveAgentRun::WAITING_EXIT_FAILURE_REASON);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/117/fail');
});

it('sends the waiting call to the right URL and parses the response in KeystoneClient', function (): void {
    Http::fake([
        'https://keystone.test/api/companion/runs/55/waiting' => Http::response([
            'run' => [
                'id' => 55,
                'status' => 'waiting_for_user',
                'waiting_since' => '2026-12-13T18:00:00+00:00',
            ],
        ], 200),
    ]);

    $client = app(KeystoneClient::class);
    $waiting = $client->markRunWaiting('https://keystone.test', 'kc_test_token', 55);

    expect($waiting)->toBeInstanceOf(RunWaitingData::class)
        ->and($waiting->id)->toBe(55)
        ->and($waiting->status)->toBe('waiting_for_user')
        ->and($waiting->waitingSince)->toBe('2026-12-13T18:00:00+00:00');

    Http::assertSent(function (Request $request): bool {
        return $request->method() === 'POST'
            && $request->url() === 'https://keystone.test/api/companion/runs/55/waiting'
            && $request->hasHeader('Authorization', 'Bearer kc_test_token')
            && $request->data() === [];
    });
});

it('reloads the ACP session via session/load when the process exits while waiting and loadSession is advertised', function (): void {
    $exitFile = $this->dataDir.'/exit-for-load.flag';
    installFakeAgyBinary(
        $this->fakeBinDir,
        'success',
        $this->logFile,
        exitFile: $exitFile,
        loadSession: true,
        replayOnLoad: true,
    );

    $waitingCount = 0;

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 118, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 709], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/118/claim' => Http::response([
            'job' => ['id' => 118, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 709], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/709' => Http::response([
            'run' => [
                'id' => 709,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-709',
                'prompt' => 'First turn before restart',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/709/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/709/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/709/waiting' => function () use (&$waitingCount, $exitFile) {
            $waitingCount++;

            if ($waitingCount === 1) {
                touch($exitFile);
            }

            return Http::response([
                'run' => ['id' => 709, 'status' => 'waiting_for_user', 'waiting_since' => '2026-11-30T20:00:01+00:00'],
            ], 200);
        },
        'https://keystone.test/api/companion/runs/709/replies' => Http::sequence()
            ->push([
                'cancel_requested' => false,
                'replies' => [
                    ['id' => 41, 'body' => 'Continue after reload', 'created_at' => '2026-11-30T20:00:03+00:00'],
                ],
            ], 200)
            ->push(['message' => 'Closed.'], 404),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $logEntries = readAcpLog($this->logFile);
    $startedPids = collect($logEntries)->where('event', 'started')->pluck('pid')->values()->all();
    $secondPid = $startedPids[1] ?? null;

    $secondProcessMessages = collect($logEntries)
        ->where('event', 'received')
        ->where('pid', $secondPid)
        ->pluck('message')
        ->values();

    $loadMessage = $secondProcessMessages->first(fn (array $m): bool => ($m['method'] ?? null) === 'session/load');

    expect($startedPids)->toHaveCount(2)
        ->and($secondProcessMessages->pluck('method')->all())->toBe(['initialize', 'session/load', 'session/prompt'])
        ->and($loadMessage['params']['sessionId'])->toBe('sess-fake-1')
        ->and(realpath($loadMessage['params']['cwd']))->toBe(realpath($this->dataDir.'/worktrees/run-709'))
        ->and($loadMessage['params']['mcpServers'])->toBe([])
        ->and($secondProcessMessages->last()['params']['prompt'][0]['text'])->toBe('Continue after reload');

    // Replayed history during session/load must not be forwarded as new run events.
    $postedTexts = collect(Http::recorded())
        ->filter(fn (array $pair): bool => $pair[0]->url() === 'https://keystone.test/api/companion/runs/709/events')
        ->flatMap(fn (array $pair): array => $pair[0]['events'] ?? [])
        ->map(fn (array $event): ?string => $event['payload']['text'] ?? null)
        ->filter()
        ->values()
        ->all();

    expect($postedTexts)->not->toContain('Replayed history message');
    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/709/finish');
});

it('finishes as failed when session/load returns an error after process exit while waiting', function (): void {
    $exitFile = $this->dataDir.'/exit-for-load-error.flag';
    installFakeAgyBinary(
        $this->fakeBinDir,
        'load_session_error',
        $this->logFile,
        exitFile: $exitFile,
        loadSession: true,
    );

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 119, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 710], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/119/claim' => Http::response([
            'job' => ['id' => 119, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 710], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/710' => Http::response([
            'run' => [
                'id' => 710,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-710',
                'prompt' => 'First turn before failed load',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/710/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/710/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/710/waiting' => function () use ($exitFile) {
            touch($exitFile);

            return Http::response([
                'run' => ['id' => 710, 'status' => 'waiting_for_user', 'waiting_since' => '2026-11-30T20:00:01+00:00'],
            ], 200);
        },
        'https://keystone.test/api/companion/runs/710/finish' => Http::response([
            'run' => ['id' => 710, 'status' => 'failed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/119/fail' => Http::response([
            'job' => ['id' => 119, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/710/finish'
        && $request['status'] === 'failed'
        && str_contains((string) $request['failure_reason'], 'stopped while waiting for a reply'));
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/119/fail');
});

it('drops an expired waiting run on the next replies poll after an earlier waiting poll without posting finish', function (int $statusCode): void {
    installFakeAgyBinary($this->fakeBinDir, 'success', $this->logFile);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 121, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 721], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/121/claim' => Http::response([
            'job' => ['id' => 121, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 721], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/721' => Http::response([
            'run' => [
                'id' => 721,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-721',
                'prompt' => 'Expire after waiting',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/721/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/721/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/721/waiting' => Http::response([
            'run' => ['id' => 721, 'status' => 'waiting_for_user', 'waiting_since' => '2026-11-30T20:00:01+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/721/replies' => Http::sequence()
            ->push(['cancel_requested' => false, 'replies' => []], 200)
            ->push(['message' => 'Closed on server.'], $statusCode),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])
        ->expectsOutputToContain('Agent run #721 was closed on Keystone.')
        ->doesntExpectOutputToContain('Active run sync issue')
        ->assertExitCode(0);

    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/721/finish');
    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/121/complete');
    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/121/fail');
})->with([
    'not found' => [404],
    'conflict' => [409],
]);

it('clears the active run and stops retrying without warning in a loop when finish returns 409', function (): void {
    installFakeAgyBinary($this->fakeBinDir, 'crash_during_prompt', $this->logFile);

    $finishCalls = 0;

    $this->sleepMillisecondsCallback = function (int $milliseconds) use (&$finishCalls): void {
        $this->clock->advanceMilliseconds($milliseconds);

        if ($finishCalls >= 2) {
            throw new AssertionFailedError("finishRun retried {$finishCalls} times after HTTP 409.");
        }
    };

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 122, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 722], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/122/claim' => Http::response([
            'job' => ['id' => 122, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 722], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/722' => Http::response([
            'run' => [
                'id' => 722,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-722',
                'prompt' => 'Finish returns 409',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/722/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/722/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/722/finish' => function () use (&$finishCalls) {
            $finishCalls++;

            return Http::response(['message' => 'This agent run has already finished.'], 409);
        },
    ]);

    $this->artisan('run', ['--max-cycles' => 1])
        ->expectsOutputToContain('Agent run #722 was closed on Keystone.')
        ->doesntExpectOutputToContain('Active run sync issue')
        ->assertExitCode(0);

    expect($finishCalls)->toBe(1);
    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/122/complete');
    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/122/fail');
});

it('clears the active run and stops retrying without warning in a loop when finish returns 404', function (): void {
    installFakeAgyBinary($this->fakeBinDir, 'crash_during_prompt', $this->logFile);

    $finishCalls = 0;

    $this->sleepMillisecondsCallback = function (int $milliseconds) use (&$finishCalls): void {
        $this->clock->advanceMilliseconds($milliseconds);

        if ($finishCalls >= 2) {
            throw new AssertionFailedError("finishRun retried {$finishCalls} times after HTTP 404.");
        }
    };

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 123, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 723], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/123/claim' => Http::response([
            'job' => ['id' => 123, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 723], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/723' => Http::response([
            'run' => [
                'id' => 723,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-723',
                'prompt' => 'Finish returns 404',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/723/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/723/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/723/finish' => function () use (&$finishCalls) {
            $finishCalls++;

            return Http::response(['message' => 'Agent run not found.'], 404);
        },
    ]);

    $this->artisan('run', ['--max-cycles' => 1])
        ->expectsOutputToContain('Agent run #723 was closed on Keystone.')
        ->doesntExpectOutputToContain('Active run sync issue')
        ->assertExitCode(0);

    expect($finishCalls)->toBe(1);
    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/123/complete');
    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/123/fail');
});

it('retries a transient error on finish without dropping the run', function (): void {
    installFakeAgyBinary($this->fakeBinDir, 'crash_during_prompt', $this->logFile);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 124, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 724], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/124/claim' => Http::response([
            'job' => ['id' => 124, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 724], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/724' => Http::response([
            'run' => [
                'id' => 724,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-724',
                'prompt' => 'Transient finish retry',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/724/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/724/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/724/finish' => Http::sequence()
            ->push(['message' => 'Temporary server error'], 500)
            ->push(['run' => ['id' => 724, 'status' => 'failed']], 200),
        'https://keystone.test/api/companion/jobs/124/fail' => Http::response([
            'job' => ['id' => 124, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])
        ->expectsOutputToContain('Active run sync issue')
        ->assertExitCode(0);

    $finishCalls = collect(Http::recorded())
        ->filter(fn (array $pair): bool => $pair[0]->url() === 'https://keystone.test/api/companion/runs/724/finish')
        ->count();

    expect($finishCalls)->toBe(2);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/124/fail');
});

it('still posts finish and syncs the job normally for completed, cancelled, and failed runs', function (string $expectedStatus): void {
    $scenario = match ($expectedStatus) {
        'completed' => 'success',
        'cancelled' => 'slow_cancel',
        'failed' => 'crash_during_prompt',
    };
    $stopReason = $expectedStatus === 'completed' ? 'max_tokens' : null;
    installFakeAgyBinary($this->fakeBinDir, $scenario, $this->logFile, stopReason: $stopReason);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 125, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 725], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/125/claim' => Http::response([
            'job' => ['id' => 125, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 725], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/725' => Http::response([
            'run' => [
                'id' => 725,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-725',
                'prompt' => "Normal {$expectedStatus} finish",
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/725/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/725/permissions/decisions' => Http::response([
            'cancel_requested' => $expectedStatus === 'cancelled',
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/725/finish' => Http::response([
            'run' => ['id' => 725, 'status' => $expectedStatus],
        ], 200),
        'https://keystone.test/api/companion/jobs/125/complete' => Http::response([
            'job' => ['id' => 125, 'status' => 'completed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/125/fail' => Http::response([
            'job' => ['id' => 125, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/725/finish'
        && $request['status'] === $expectedStatus);

    if ($expectedStatus === 'completed') {
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/125/complete');
        Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/125/fail');
    } else {
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/125/fail');
        Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/125/complete');
    }
})->with(['completed', 'cancelled', 'failed']);

it('reproduces process exit while waiting after server expiry (409 on finish) without looping', function (): void {
    $exitFile = $this->dataDir.'/exit-after-server-expiry.flag';
    installFakeAgyBinary($this->fakeBinDir, 'success', $this->logFile, exitFile: $exitFile);

    $finishCalls = 0;

    $this->sleepMillisecondsCallback = function (int $milliseconds) use (&$finishCalls): void {
        $this->clock->advanceMilliseconds($milliseconds);

        if ($finishCalls >= 2) {
            throw new AssertionFailedError("finishRun looped {$finishCalls} times with HTTP 409 after process exited while waiting.");
        }
    };

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 126, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 726], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/126/claim' => Http::response([
            'job' => ['id' => 126, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 726], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/726' => Http::response([
            'run' => [
                'id' => 726,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-726',
                'prompt' => 'Wait until server waiting_timeout then process exits',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/726/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/726/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/726/waiting' => Http::response([
            'run' => ['id' => 726, 'status' => 'waiting_for_user', 'waiting_since' => '2026-11-30T20:00:01+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/726/replies' => function () use ($exitFile) {
            // Keystone FetchAgentRunRepliesAction returns 200 even after waiting_timeout expired the run;
            // simulate the ACP process then exiting while the companion is still in waiting phase.
            touch($exitFile);

            return Http::response([
                'cancel_requested' => false,
                'replies' => [],
            ], 200);
        },
        'https://keystone.test/api/companion/runs/726/finish' => function () use (&$finishCalls) {
            $finishCalls++;

            return Http::response(['message' => 'This agent run has already finished.'], 409);
        },
    ]);

    $this->artisan('run', ['--max-cycles' => 1])
        ->expectsOutputToContain('Agent run #726 was closed on Keystone.')
        ->doesntExpectOutputToContain('Active run sync issue')
        ->assertExitCode(0);

    expect($finishCalls)->toBe(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/726/finish'
        && $request['status'] === 'failed'
        && $request['failure_reason'] === ActiveAgentRun::WAITING_EXIT_FAILURE_REASON);
    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/126/complete');
    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/126/fail');
});

it('starts an OpenCode run with opencode acp and sets initial mode plan instead of accept-edits', function (): void {
    installFakeOpenCodeBinary($this->fakeBinDir, 'success', $this->logFile);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 130, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 801], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/130/claim' => Http::response([
            'job' => ['id' => 130, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 801], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/801' => Http::response([
            'run' => [
                'id' => 801,
                'agent' => 'opencode',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-801',
                'prompt' => 'Draft the implementation plan',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/801/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/801/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/801/waiting' => Http::response([
            'run' => ['id' => 801, 'status' => 'waiting_for_user', 'waiting_since' => '2026-12-14T20:00:01+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/801/replies' => Http::response([
            'cancel_requested' => true,
            'replies' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/801/finish' => Http::response([
            'run' => ['id' => 801, 'status' => 'cancelled'],
        ], 200),
        'https://keystone.test/api/companion/jobs/130/fail' => Http::response([
            'job' => ['id' => 130, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $logEntries = readAcpLog($this->logFile);
    $started = collect($logEntries)->firstWhere('event', 'started');
    $receivedMethods = collect($logEntries)
        ->where('event', 'received')
        ->pluck('message.method')
        ->filter()
        ->values()
        ->all();
    $setModeMessage = collect($logEntries)
        ->where('event', 'received')
        ->first(fn (array $entry): bool => ($entry['message']['method'] ?? null) === 'session/set_mode');

    expect($started['argv'])->toBe(['acp'])
        ->and($receivedMethods)->toBe(['initialize', 'session/new', 'session/set_mode', 'session/prompt'])
        ->and($setModeMessage['message']['params']['modeId'])->toBe('plan');
});

it('reports the OpenCode missing binary error when opencode is not on PATH', function (): void {
    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response([
            'heartbeat_interval' => 15,
            'jobs' => [
                ['id' => 131, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 802], 'status' => 'pending'],
            ],
        ], 200),
        'https://keystone.test/api/companion/jobs/131/claim' => Http::response([
            'job' => ['id' => 131, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 802], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/802' => Http::response([
            'run' => [
                'id' => 802,
                'agent' => 'opencode',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-802',
                'prompt' => 'Missing opencode',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/802/finish' => Http::response([
            'run' => ['id' => 802, 'status' => 'failed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/131/fail' => Http::response([
            'job' => ['id' => 131, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    expect(is_file($this->logFile))->toBeFalse();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/802/finish'
        && $request['status'] === 'failed'
        && $request['failure_reason'] === 'OpenCode CLI binary was not found on PATH.');
});

it('switches an OpenCode run to build mode before sending a reply with mode_id build', function (): void {
    installFakeOpenCodeBinary($this->fakeBinDir, 'success', $this->logFile);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 132, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 803], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/132/claim' => Http::response([
            'job' => ['id' => 132, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 803], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/803' => Http::response([
            'run' => [
                'id' => 803,
                'agent' => 'opencode',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-803',
                'prompt' => 'Plan the feature',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/803/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/803/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/803/waiting' => Http::response([
            'run' => ['id' => 803, 'status' => 'waiting_for_user', 'waiting_since' => '2026-12-14T20:00:01+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/803/replies' => Http::sequence()
            ->push([
                'cancel_requested' => false,
                'replies' => [
                    ['id' => 21, 'body' => 'Execute the plan.', 'mode_id' => 'build', 'created_at' => '2026-12-14T20:00:02+00:00'],
                ],
            ], 200)
            ->push(['message' => 'Closed.'], 404),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $logEntries = readAcpLog($this->logFile);
    $receivedMessages = collect($logEntries)
        ->where('event', 'received')
        ->pluck('message')
        ->values();

    $setModes = $receivedMessages->filter(fn (array $m): bool => ($m['method'] ?? null) === 'session/set_mode')->values();
    $prompts = $receivedMessages->filter(fn (array $m): bool => ($m['method'] ?? null) === 'session/prompt')->values();

    expect($receivedMessages->pluck('method')->filter()->values()->all())->toBe([
        'initialize',
        'session/new',
        'session/set_mode',
        'session/prompt',
        'session/set_mode',
        'session/prompt',
    ])
        ->and($setModes)->toHaveCount(2)
        ->and($setModes[0]['params']['modeId'])->toBe('plan')
        ->and($setModes[1]['params'])->toBe(['sessionId' => 'sess-fake-1', 'modeId' => 'build'])
        ->and($prompts[0]['params']['prompt'][0]['text'])->toBe('Plan the feature')
        ->and($prompts[1]['params']['prompt'][0]['text'])->toBe('Execute the plan.');

    $buildResponseIdx = collect($logEntries)->search(fn (array $e): bool => ($e['event'] ?? null) === 'set_mode_responded' && ($e['modeId'] ?? null) === 'build');
    $secondPromptIdx = collect($logEntries)->search(fn (array $e): bool => ($e['event'] ?? null) === 'received' && ($e['message']['method'] ?? null) === 'session/prompt' && ($e['message']['params']['prompt'][0]['text'] ?? null) === 'Execute the plan.');

    expect($buildResponseIdx)->not->toBeFalse()
        ->and($secondPromptIdx)->not->toBeFalse()
        ->and($buildResponseIdx)->toBeLessThan($secondPromptIdx);
});

it('finishes the run as failed without sending the prompt when session/set_mode build returns an error', function (): void {
    installFakeOpenCodeBinary($this->fakeBinDir, 'success', $this->logFile, setModeErrorMode: 'build');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 133, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 804], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/133/claim' => Http::response([
            'job' => ['id' => 133, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 804], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/804' => Http::response([
            'run' => [
                'id' => 804,
                'agent' => 'opencode',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-804',
                'prompt' => 'Plan first',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/804/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/804/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/804/waiting' => Http::response([
            'run' => ['id' => 804, 'status' => 'waiting_for_user', 'waiting_since' => '2026-12-14T20:00:01+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/804/replies' => Http::response([
            'cancel_requested' => false,
            'replies' => [
                ['id' => 22, 'body' => 'Execute the plan.', 'mode_id' => 'build', 'created_at' => '2026-12-14T20:00:02+00:00'],
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/804/finish' => Http::response([
            'run' => ['id' => 804, 'status' => 'failed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/133/fail' => Http::response([
            'job' => ['id' => 133, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $receivedMethods = collect(readAcpLog($this->logFile))
        ->where('event', 'received')
        ->pluck('message.method')
        ->filter()
        ->values()
        ->all();

    expect($receivedMethods)->toBe([
        'initialize',
        'session/new',
        'session/set_mode',
        'session/prompt',
        'session/set_mode',
    ]);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/804/finish'
        && $request['status'] === 'failed'
        && $request['failure_reason'] === 'Could not switch OpenCode to build mode.');
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/133/fail');
});

it('ignores and logs an unknown reply mode_id without applying set_mode or stopping the run', function (): void {
    Log::spy();
    installFakeOpenCodeBinary($this->fakeBinDir, 'success', $this->logFile);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 134, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 805], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/134/claim' => Http::response([
            'job' => ['id' => 134, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 805], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/805' => Http::response([
            'run' => [
                'id' => 805,
                'agent' => 'opencode',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-805',
                'prompt' => 'Plan first',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/805/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/805/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/805/waiting' => Http::response([
            'run' => ['id' => 805, 'status' => 'waiting_for_user', 'waiting_since' => '2026-12-14T20:00:01+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/805/replies' => Http::sequence()
            ->push([
                'cancel_requested' => false,
                'replies' => [
                    ['id' => 23, 'body' => 'Keep refining plan', 'mode_id' => 'gentle-orchestrator', 'created_at' => '2026-12-14T20:00:02+00:00'],
                ],
            ], 200)
            ->push(['message' => 'Closed.'], 404),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $receivedMethods = collect(readAcpLog($this->logFile))
        ->where('event', 'received')
        ->pluck('message.method')
        ->filter()
        ->values()
        ->all();

    expect($receivedMethods)->toBe([
        'initialize',
        'session/new',
        'session/set_mode',
        'session/prompt',
        'session/prompt',
    ]);

    Log::shouldHaveReceived('warning')->once();
    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/805/finish');
});

it('starts a Codex run with codex-acp and sets the auto mode without plan', function (): void {
    $fixture = realpath(__DIR__.'/../Fixtures/fake-acp-agent.php');
    $script = "#!/bin/sh\n"
        .'FAKE_ACP_SCENARIO=\'success\' FAKE_ACP_LOG='.escapeshellarg($this->logFile).' '
        .'exec '.escapeshellarg(PHP_BINARY).' '.escapeshellarg((string) $fixture)." \"\$@\"\n";
    file_put_contents($this->fakeBinDir.'/codex-acp', $script);
    chmod($this->fakeBinDir.'/codex-acp', 0755);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 131, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 802], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/131/claim' => Http::response([
            'job' => ['id' => 131, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 802], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/802' => Http::response([
            'run' => [
                'id' => 802,
                'agent' => 'codex',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-802',
                'prompt' => 'Create the file',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/802/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/802/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/802/waiting' => Http::response([
            'run' => ['id' => 802, 'status' => 'waiting_for_user', 'waiting_since' => '2026-12-14T20:00:01+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/802/replies' => Http::response([
            'cancel_requested' => true,
            'replies' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/802/finish' => Http::response([
            'run' => ['id' => 802, 'status' => 'cancelled'],
        ], 200),
        'https://keystone.test/api/companion/jobs/131/fail' => Http::response([
            'job' => ['id' => 131, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $logEntries = readAcpLog($this->logFile);
    $started = collect($logEntries)->firstWhere('event', 'started');
    $receivedMethods = collect($logEntries)
        ->where('event', 'received')
        ->pluck('message.method')
        ->filter()
        ->values()
        ->all();
    $setModeMessage = collect($logEntries)
        ->where('event', 'received')
        ->first(fn (array $entry): bool => ($entry['message']['method'] ?? null) === 'session/set_mode');

    expect($started['argv'])->toBe([])
        ->and($receivedMethods)->toBe(['initialize', 'session/new', 'session/set_mode', 'session/set_config_option', 'session/prompt'])
        ->and($setModeMessage['message']['params']['modeId'])->toBe('auto');
});

it('starts a Claude Code run with claude-agent-acp and sets the accept-edits mode without plan', function (): void {
    $fixture = realpath(__DIR__.'/../Fixtures/fake-acp-agent.php');
    $script = "#!/bin/sh\n"
        .'FAKE_ACP_SCENARIO=\'success\' FAKE_ACP_LOG='.escapeshellarg($this->logFile).' '
        .'exec '.escapeshellarg(PHP_BINARY).' '.escapeshellarg((string) $fixture)." \"\$@\"\n";
    file_put_contents($this->fakeBinDir.'/claude-agent-acp', $script);
    chmod($this->fakeBinDir.'/claude-agent-acp', 0755);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 141, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 811], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/141/claim' => Http::response([
            'job' => ['id' => 141, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 811], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/811' => Http::response([
            'run' => [
                'id' => 811,
                'agent' => 'claude-code',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-811',
                'prompt' => 'Create the file',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/811/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/811/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/811/waiting' => Http::response([
            'run' => ['id' => 811, 'status' => 'waiting_for_user', 'waiting_since' => '2026-12-14T20:00:01+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/811/replies' => Http::response([
            'cancel_requested' => true,
            'replies' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/811/finish' => Http::response([
            'run' => ['id' => 811, 'status' => 'cancelled'],
        ], 200),
        'https://keystone.test/api/companion/jobs/141/fail' => Http::response([
            'job' => ['id' => 141, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $logEntries = readAcpLog($this->logFile);
    $started = collect($logEntries)->firstWhere('event', 'started');
    $receivedMethods = collect($logEntries)
        ->where('event', 'received')
        ->pluck('message.method')
        ->filter()
        ->values()
        ->all();
    $setModeMessage = collect($logEntries)
        ->where('event', 'received')
        ->first(fn (array $entry): bool => ($entry['message']['method'] ?? null) === 'session/set_mode');

    expect($started['argv'])->toBe([])
        ->and($receivedMethods)->toBe(['initialize', 'session/new', 'session/set_mode', 'session/prompt'])
        ->and($setModeMessage['message']['params']['modeId'])->toBe('acceptEdits');
});
