<?php

use App\Contracts\Clock;
use App\Contracts\Sleeper;
use App\Data\CompanionConfigData;
use App\Enums\AgentCli;
use App\Services\AgentDetector;
use App\Services\ConfigStore;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->configDir = createTempTestDir('keystone-companion-run');
    $this->fakeBinDir = createTempTestDir('keystone-companion-run-bins');

    $store = new ConfigStore($this->configDir);
    $store->save(new CompanionConfigData('https://keystone.test', 'kc_valid_device_token_12345'));

    $this->app->instance(ConfigStore::class, $store);
    $this->app->instance(AgentDetector::class, new AgentDetector($this->fakeBinDir));

    $clock = new class implements Clock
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

        public function advanceSeconds(int $seconds): void
        {
            $this->current = $this->current->addSeconds($seconds);
        }

        public function advanceMilliseconds(int $milliseconds): void
        {
            $this->current = $this->current->addMilliseconds($milliseconds);
        }
    };
    $this->clock = $clock;
    $this->app->instance(Clock::class, $clock);

    $this->sleeper = new class($this) implements Sleeper
    {
        /** @var list<int> */
        public array $sleptSeconds = [];

        /** @var list<int> */
        public array $sleptMilliseconds = [];

        public function __construct(private readonly object $testCase) {}

        public function sleep(int $seconds, ?callable $shouldStop = null): void
        {
            $this->sleptSeconds[] = $seconds;
            $this->testCase->clock->advanceSeconds($seconds);
        }

        public function sleepMilliseconds(int $milliseconds, ?callable $shouldStop = null): void
        {
            $this->sleptMilliseconds[] = $milliseconds;
            if (is_callable($this->testCase->sleepMillisecondsCallback ?? null)) {
                ($this->testCase->sleepMillisecondsCallback)($milliseconds);

                return;
            }
            $this->testCase->clock->advanceMilliseconds($milliseconds);
        }
    };
    $this->app->instance(Sleeper::class, $this->sleeper);
});

afterEach(function (): void {
    removeTempTestDir($this->configDir ?? null);
    removeTempTestDir($this->dataDir ?? null);
    removeTempTestDir($this->fakeBinDir ?? null);
    removeTempTestDir($this->repoDir ?? null);
});

it('sends heartbeats with detected agents, completes Ping jobs, fails unknown job types, and skips 409 conflicts', function (): void {
    $script = "#!/bin/sh\necho '2.1.0 (Claude Code)'\n";
    file_put_contents($this->fakeBinDir.'/claude', $script);
    chmod($this->fakeBinDir.'/claude', 0755);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response([
            'heartbeat_interval' => 15,
            'jobs' => [
                ['id' => 10, 'type' => 'ping', 'payload' => ['device_id' => 1], 'status' => 'pending'],
                ['id' => 11, 'type' => 'run_agent', 'payload' => ['device_id' => 1], 'status' => 'pending'],
                ['id' => 12, 'type' => 'ping', 'payload' => ['device_id' => 1], 'status' => 'pending'],
            ],
        ], 200),
        'https://keystone.test/api/companion/jobs/10/claim' => Http::response([
            'job' => ['id' => 10, 'type' => 'ping', 'payload' => ['device_id' => 1], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/10/complete' => Http::response([
            'job' => ['id' => 10, 'type' => 'ping', 'status' => 'completed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/11/claim' => Http::response([
            'job' => ['id' => 11, 'type' => 'run_agent', 'payload' => ['device_id' => 1], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/11/fail' => Http::response([
            'job' => ['id' => 11, 'type' => 'run_agent', 'status' => 'failed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/12/claim' => Http::response([
            'message' => 'This companion job has already been claimed or finished.',
        ], 409),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])
        ->assertExitCode(0);

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/heartbeat'
            && $request->hasHeader('Authorization', 'Bearer kc_valid_device_token_12345')
            && $request['agents'] === [['name' => AgentCli::ClaudeCode->value, 'version' => '2.1.0']];
    });

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/jobs/10/complete'
            && ($request['result']['pong'] ?? false) === true
            && filled($request['result']['companion_version'] ?? null);
    });

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/jobs/11/fail'
            && $request['reason'] === 'Unsupported job type'
            && $request['error_code'] === 'unknown_job_type';
    });

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/jobs/12/complete'));
});

it('rejects a retired run_brief_draft job as an unsupported type and keeps processing later jobs', function (): void {
    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response([
            'heartbeat_interval' => 15,
            'jobs' => [
                ['id' => 20, 'type' => 'run_brief_draft', 'payload' => ['run_brief_id' => 5], 'status' => 'pending'],
                ['id' => 21, 'type' => 'ping', 'payload' => ['device_id' => 1], 'status' => 'pending'],
            ],
        ], 200),
        'https://keystone.test/api/companion/jobs/20/claim' => Http::response([
            'job' => ['id' => 20, 'type' => 'run_brief_draft', 'payload' => ['run_brief_id' => 5], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/20/fail' => Http::response([
            'job' => ['id' => 20, 'type' => 'run_brief_draft', 'status' => 'failed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/21/claim' => Http::response([
            'job' => ['id' => 21, 'type' => 'ping', 'payload' => ['device_id' => 1], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/21/complete' => Http::response([
            'job' => ['id' => 21, 'type' => 'ping', 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])
        ->expectsOutputToContain('Rejected unsupported job type [run_brief_draft] for job #20.')
        ->assertExitCode(0);

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/jobs/20/fail'
            && $request['reason'] === 'Unsupported job type'
            && $request['error_code'] === 'unknown_job_type';
    });

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/21/complete');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/run-briefs/'));
});

it('stops cleanly on 401 with the unpaired or revoked guidance message and exits non-zero', function (): void {
    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response([
            'message' => 'Unauthenticated.',
        ], 401),
    ]);

    $this->artisan('run', ['--max-cycles' => 5])
        ->expectsOutputToContain('This computer was unpaired or revoked. Run `keystone-companion pair` again.')
        ->doesntExpectOutputToContain('kc_valid_device_token_12345')
        ->assertExitCode(1);
});

it('retries with bounded backoff on server errors without crashing the loop', function (): void {
    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push(['message' => 'Server Error'], 500)
            ->push(['heartbeat_interval' => 15, 'jobs' => []], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 2])
        ->doesntExpectOutputToContain('kc_valid_device_token_12345')
        ->assertExitCode(0);

    expect($this->sleeper->sleptSeconds)->toBe([5]);
});

it('applies 500 ms permission polling independently per active run and active ask with no extra polls when idle', function (): void {
    $this->dataDir = createTempTestDir('keystone-companion-run-data');
    $this->repoDir = createTempTestDir('keystone-companion-run-repo');
    $finishFile = $this->dataDir.'/finish-concurrent.flag';

    (new Process(['git', 'init', '-b', 'main', $this->repoDir]))->mustRun();
    (new Process(['git', '-C', $this->repoDir, 'config', 'user.email', 'test@example.com']))->mustRun();
    (new Process(['git', '-C', $this->repoDir, 'config', 'user.name', 'Test User']))->mustRun();
    file_put_contents($this->repoDir.'/README.md', "# Demo\n");
    (new Process(['git', '-C', $this->repoDir, 'add', 'README.md']))->mustRun();
    (new Process(['git', '-C', $this->repoDir, 'commit', '-m', 'Initial commit']))->mustRun();

    $store = new ConfigStore($this->configDir, $this->dataDir);
    $store->save(new CompanionConfigData(
        server: 'https://keystone.test',
        token: 'kc_valid_device_token_12345',
        links: [7 => realpath($this->repoDir)],
    ));
    $this->app->instance(ConfigStore::class, $store);

    $fixture = realpath(__DIR__.'/../Fixtures/fake-acp-agent.php');
    $script = "#!/bin/sh\n"
        ."if [ \"\$1\" = \"--version\" ]; then\n"
        ."  echo 'antigravity-cli 1.5.20'\n"
        ."  exit 0\n"
        ."fi\n"
        ."SCENARIO='wait_file'\n"
        ."case \"\$(pwd)\" in\n"
        ."  *worktrees*) SCENARIO='permission' ;;\n"
        ."esac\n"
        .'FAKE_ACP_SCENARIO="$SCENARIO" '
        .'FAKE_ACP_FINISH_FILE='.escapeshellarg($finishFile).' '
        .'exec '.escapeshellarg(PHP_BINARY).' '.escapeshellarg((string) $fixture)." \"\$@\"\n";

    $path = $this->fakeBinDir.'/agy';
    file_put_contents($path, $script);
    chmod($path, 0755);

    $runPermPostedAt = null;
    $runDecidedAt = null;
    $finishAt = null;
    $runPendingPolls = 0;
    $runDecisionTimes = [];
    $askDecisionTimes = [];

    $this->sleepMillisecondsCallback = function (int $milliseconds) use (&$finishAt, $finishFile): void {
        usleep(15_000);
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
                    ['id' => 501, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 101], 'status' => 'pending'],
                    ['id' => 502, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 102], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs' => Http::response(['poll_interval' => 5, 'jobs' => []], 200),
        'https://keystone.test/api/companion/jobs/501/claim' => Http::response([
            'job' => ['id' => 501, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 101], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/jobs/502/claim' => Http::response([
            'job' => ['id' => 502, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 102], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/101' => Http::response([
            'run' => [
                'id' => 101,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-101',
                'prompt' => 'Run with pending permission',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/101/permissions' => function () use (&$runPermPostedAt) {
            $runPermPostedAt = $this->clock->now();

            return Http::response([
                'permission' => ['id' => 991, 'acp_request_id' => 'perm-req-1', 'status' => 'pending'],
            ], 201);
        },
        'https://keystone.test/api/companion/runs/101/permissions/decisions' => function () use (
            &$runPermPostedAt,
            &$runDecidedAt,
            &$finishAt,
            &$runPendingPolls,
            &$runDecisionTimes,
        ) {
            $runDecisionTimes[] = $this->clock->now();

            if ($runPermPostedAt === null) {
                return Http::response(['cancel_requested' => false, 'decisions' => []], 200);
            }

            if ($runDecidedAt === null) {
                $runPendingPolls++;

                if ($runPendingPolls < 4) {
                    return Http::response(['cancel_requested' => false, 'decisions' => []], 200);
                }

                $runDecidedAt = $this->clock->now();
                $finishAt = $runDecidedAt->addMilliseconds(4500);
            }

            return Http::response([
                'cancel_requested' => false,
                'decisions' => [
                    [
                        'id' => 991,
                        'acp_request_id' => 'perm-req-1',
                        'status' => 'allowed',
                        'chosen_option_id' => 'allow',
                    ],
                ],
            ], 200);
        },
        'https://keystone.test/api/companion/runs/101/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/101/waiting' => Http::response([
            'run' => ['id' => 101, 'status' => 'waiting_for_user', 'waiting_since' => '2026-11-30T20:00:05+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/101/replies' => Http::response([
            'message' => 'Closed.',
        ], 404),
        'https://keystone.test/api/companion/asks/102' => Http::response([
            'ask' => [
                'id' => 102,
                'ai_conversation_id' => 12,
                'project_id' => 7,
                'status' => 'pending',
                'project_context' => 'Context',
                'history' => [],
                'question' => 'Concurrent ask with no permission',
            ],
        ], 200),
        'https://keystone.test/api/companion/asks/102/chunks' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'message_status' => 'pending',
            'cancel_requested' => false,
        ], 201),
        'https://keystone.test/api/companion/asks/102/permissions/decisions' => function () use (&$askDecisionTimes) {
            $askDecisionTimes[] = $this->clock->now();

            return Http::response(['cancel_requested' => false, 'decisions' => []], 200);
        },
        'https://keystone.test/api/companion/asks/102/finish' => Http::response([
            'message' => ['id' => 102, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 2])->assertExitCode(0);

    $pendingRunPolls = array_values(array_filter(
        $runDecisionTimes,
        fn (CarbonImmutable $t): bool => $t->gte($runPermPostedAt) && $t->lte($runDecidedAt),
    ));

    expect($pendingRunPolls)->toHaveCount(4);

    for ($i = 1; $i < count($pendingRunPolls); $i++) {
        expect((int) $pendingRunPolls[$i - 1]->diffInMilliseconds($pendingRunPolls[$i]))->toBe(500);
    }

    // Concurrent ask had no pending permissions so it kept 2 s polling throughout.
    expect(count($askDecisionTimes))->toBeGreaterThanOrEqual(2);

    for ($i = 1; $i < count($askDecisionTimes); $i++) {
        expect((int) $askDecisionTimes[$i - 1]->diffInMilliseconds($askDecisionTimes[$i]))->toBe(2000);
    }

    // Pump stayed at 100 ms while active, and switched to idle sleep once finished.
    expect(array_values(array_unique($this->sleeper->sleptMilliseconds)))->toBe([100])
        ->and($this->sleeper->sleptSeconds)->not->toBeEmpty();
});

it('flushes queued ask chunks at 300 ms separately from 2 s decision polls and skips empty ticks', function (): void {
    $this->dataDir = createTempTestDir('keystone-companion-run-chunk-data');
    $this->repoDir = createTempTestDir('keystone-companion-run-chunk-repo');
    $streamDir = createTempTestDir('keystone-companion-run-chunk-stream');

    try {
        (new Process(['git', 'init', '-b', 'main', $this->repoDir]))->mustRun();
        (new Process(['git', '-C', $this->repoDir, 'config', 'user.email', 'test@example.com']))->mustRun();
        (new Process(['git', '-C', $this->repoDir, 'config', 'user.name', 'Test User']))->mustRun();
        file_put_contents($this->repoDir.'/README.md', "# Demo\n");
        (new Process(['git', '-C', $this->repoDir, 'add', 'README.md']))->mustRun();
        (new Process(['git', '-C', $this->repoDir, 'commit', '-m', 'Initial commit']))->mustRun();

        $store = new ConfigStore($this->configDir, $this->dataDir);
        $store->save(new CompanionConfigData(
            server: 'https://keystone.test',
            token: 'kc_valid_device_token_12345',
            links: [7 => realpath($this->repoDir)],
        ));
        $this->app->instance(ConfigStore::class, $store);

        $fixture = realpath(__DIR__.'/../Fixtures/fake-acp-agent.php');
        $script = "#!/bin/sh\n"
            ."if [ \"\$1\" = \"--version\" ]; then\n"
            ."  echo 'antigravity-cli 1.5.20'\n"
            ."  exit 0\n"
            ."fi\n"
            .'FAKE_ACP_SCENARIO=ask_stream '
            .'FAKE_ACP_STREAM_DIR='.escapeshellarg($streamDir).' '
            .'exec '.escapeshellarg(PHP_BINARY).' '.escapeshellarg((string) $fixture)." \"\$@\"\n";

        $path = $this->fakeBinDir.'/agy';
        file_put_contents($path, $script);
        chmod($path, 0755);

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

        $streamStartedAt = null;
        $sentSteps = [];
        $chunkTimes = [];
        $decisionTimes = [];

        $this->sleepMillisecondsCallback = function (int $milliseconds) use (
            &$streamStartedAt,
            &$sentSteps,
            $streamDir,
            $pushStream,
        ): void {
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

            if ($elapsed === 100 || $elapsed === 200 || $elapsed === 400 || $elapsed === 700) {
                $pushStream(sprintf('%04d-chunk', $elapsed), [
                    'jsonrpc' => '2.0',
                    'method' => 'session/update',
                    'params' => [
                        'sessionId' => 'sess-fake-1',
                        'update' => [
                            'sessionUpdate' => 'agent_message_chunk',
                            'content' => ['type' => 'text', 'text' => "c{$elapsed}|"],
                        ],
                    ],
                ]);
            } elseif ($elapsed === 4000) {
                $pushStream('4000-finish', ['finish' => true]);
            }
        };

        Http::fake([
            'https://keystone.test/api/companion/heartbeat' => Http::sequence()
                ->push([
                    'heartbeat_interval' => 15,
                    'jobs' => [
                        ['id' => 503, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 103], 'status' => 'pending'],
                    ],
                ], 200)
                ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
            'https://keystone.test/api/companion/jobs/503/claim' => Http::response([
                'job' => ['id' => 503, 'type' => 'ask_agent', 'payload' => ['ai_message_id' => 103], 'status' => 'claimed'],
            ], 200),
            'https://keystone.test/api/companion/asks/103' => Http::response([
                'ask' => [
                    'id' => 103,
                    'ai_conversation_id' => 12,
                    'project_id' => 7,
                    'status' => 'pending',
                    'project_context' => 'Context',
                    'history' => [],
                    'question' => 'Stream cadence check',
                ],
            ], 200),
            'https://keystone.test/api/companion/asks/103/chunks' => function (Request $request) use (&$chunkTimes) {
                $chunkTimes[] = $this->clock->now();

                return Http::response([
                    'appended' => count($request['chunks']),
                    'last_sequence' => $request['chunks'][array_key_last($request['chunks'])]['sequence'],
                    'message_status' => 'pending',
                    'cancel_requested' => false,
                ], 201);
            },
            'https://keystone.test/api/companion/asks/103/permissions/decisions' => function () use (&$decisionTimes) {
                $decisionTimes[] = $this->clock->now();

                return Http::response(['cancel_requested' => false, 'decisions' => []], 200);
            },
            'https://keystone.test/api/companion/asks/103/finish' => Http::response([
                'message' => ['id' => 103, 'status' => 'completed'],
            ], 200),
        ]);

        $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

        expect($streamStartedAt)->not->toBeNull();
        $chunkOffsets = array_map(
            fn (CarbonImmutable $t): int => (int) $streamStartedAt->diffInMilliseconds($t),
            $chunkTimes,
        );

        expect($chunkOffsets)->toBe([100, 400, 700]);
        expect(count($decisionTimes))->toBeGreaterThanOrEqual(2);
        for ($i = 1; $i < count($decisionTimes); $i++) {
            expect((int) $decisionTimes[$i - 1]->diffInMilliseconds($decisionTimes[$i]))->toBe(2000);
        }
    } finally {
        removeTempTestDir($streamDir);
    }
});
