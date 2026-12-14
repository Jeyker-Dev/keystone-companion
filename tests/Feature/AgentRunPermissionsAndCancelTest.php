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
    $this->configDir = createTempTestDir('keystone-companion-perm-cfg');
    $this->dataDir = createTempTestDir('keystone-companion-perm-data');
    $this->fakeBinDir = createTempTestDir('keystone-companion-perm-bin');
    $this->repoDir = createTempTestDir('keystone-companion-perm-repo');
    $this->logFile = $this->dataDir.'/acp-log.jsonl';

    (new Process(['git', 'init', '-b', 'main', $this->repoDir]))->mustRun();
    (new Process(['git', '-C', $this->repoDir, 'config', 'user.email', 'test@example.com']))->mustRun();
    (new Process(['git', '-C', $this->repoDir, 'config', 'user.name', 'Test User']))->mustRun();
    file_put_contents($this->repoDir.'/README.md', "# Demo\n");
    (new Process(['git', '-C', $this->repoDir, 'add', 'README.md']))->mustRun();
    (new Process(['git', '-C', $this->repoDir, 'commit', '-m', 'Initial commit']))->mustRun();

    $store = new ConfigStore($this->configDir, $this->dataDir);
    $store->save(new CompanionConfigData(
        server: 'https://keystone.test',
        token: 'kc_perm_device_token_12345',
        links: [7 => realpath($this->repoDir)],
    ));

    $this->app->instance(ConfigStore::class, $store);
    $this->app->instance(AgentDetector::class, new AgentDetector($this->fakeBinDir));

    $this->clock = new class implements Clock
    {
        public CarbonImmutable $current;

        public function __construct()
        {
            $this->current = CarbonImmutable::parse('2026-11-30 21:00:00');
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

    $this->installAgy = function (string $scenario, ?string $touchFile = null, ?string $finishFile = null): void {
        $fixture = realpath(__DIR__.'/../Fixtures/fake-acp-agent.php');
        $touchEnv = $touchFile !== null ? 'FAKE_ACP_TOUCH_FILE='.escapeshellarg($touchFile).' ' : '';
        $finishEnv = $finishFile !== null ? 'FAKE_ACP_FINISH_FILE='.escapeshellarg($finishFile).' ' : '';

        $script = "#!/bin/sh\n"
            ."if [ \"\$1\" = \"--version\" ]; then\n"
            ."  echo 'antigravity-cli 1.5.20'\n"
            ."  exit 0\n"
            ."fi\n"
            .'FAKE_ACP_SCENARIO='.escapeshellarg($scenario).' '
            .'FAKE_ACP_LOG='.escapeshellarg($this->logFile).' '
            .$touchEnv
            .$finishEnv
            .'exec '.escapeshellarg(PHP_BINARY).' '.escapeshellarg((string) $fixture)." \"\$@\"\n";

        $path = $this->fakeBinDir.'/agy';
        file_put_contents($path, $script);
        chmod($path, 0755);
    };

    $this->readLog = function (): array {
        if (! is_file($this->logFile)) {
            return [];
        }

        $lines = file($this->logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

        return array_map(static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR), $lines);
    };
});

afterEach(function (): void {
    removeTempTestDir($this->configDir ?? null);
    removeTempTestDir($this->dataDir ?? null);
    removeTempTestDir($this->fakeBinDir ?? null);
    removeTempTestDir($this->repoDir ?? null);
});

it('relays session/request_permission and replies with selected option on Allowed and Denied decisions', function (string $decisionStatus, string $optionId): void {
    ($this->installAgy)('permission');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response([
            'heartbeat_interval' => 15,
            'jobs' => [
                ['id' => 201, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 71], 'status' => 'pending'],
            ],
        ], 200),
        'https://keystone.test/api/companion/jobs/201/claim' => Http::response([
            'job' => ['id' => 201, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 71], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/71' => Http::response([
            'run' => [
                'id' => 71,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-71',
                'prompt' => 'Run tests',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/71/permissions' => Http::response([
            'permission' => ['id' => 901, 'acp_request_id' => 'perm-req-1', 'status' => 'pending'],
        ], 201),
        'https://keystone.test/api/companion/runs/71/permissions/decisions' => function () use ($decisionStatus, $optionId) {
            $permissionPosted = collect(Http::recorded())
                ->contains(fn (array $pair): bool => $pair[0]->url() === 'https://keystone.test/api/companion/runs/71/permissions');

            if (! $permissionPosted) {
                return Http::response(['cancel_requested' => false, 'decisions' => []], 200);
            }

            return Http::response([
                'cancel_requested' => false,
                'decisions' => [
                    [
                        'id' => 901,
                        'acp_request_id' => 'perm-req-1',
                        'status' => $decisionStatus,
                        'chosen_option_id' => $optionId,
                    ],
                ],
            ], 200);
        },
        'https://keystone.test/api/companion/runs/71/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/71/waiting' => Http::response([
            'run' => ['id' => 71, 'status' => 'waiting_for_user', 'waiting_since' => '2026-11-30T21:00:05+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/71/replies' => Http::response([
            'cancel_requested' => true,
            'replies' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/71/finish' => Http::response([
            'run' => ['id' => 71, 'status' => 'cancelled'],
        ], 200),
        'https://keystone.test/api/companion/jobs/201/fail' => Http::response([
            'job' => ['id' => 201, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/runs/71/permissions'
            && $request['acp_request_id'] === 'perm-req-1'
            && $request['title'] === 'php artisan test --compact'
            && $request['kind'] === 'execute'
            && count($request['options']) === 2;
    });

    $permissionResponses = collect(($this->readLog)())
        ->where('event', 'received')
        ->pluck('message')
        ->filter(fn (array $msg): bool => ! isset($msg['method']) && ($msg['id'] ?? null) === 'perm-req-1')
        ->values();

    expect($permissionResponses)->toHaveCount(1)
        ->and($permissionResponses->first()['result']['outcome'])->toBe([
            'outcome' => 'selected',
            'optionId' => $optionId,
        ]);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/71/waiting');
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/71/finish' && $request['status'] === 'cancelled');
})->with([
    'allowed' => ['allowed', 'allow'],
    'denied' => ['denied', 'deny'],
]);

it('replies with reject_once when server decision is expired or when local 300s timeout elapses', function (bool $serverExpired): void {
    ($this->installAgy)('permission');

    $this->advanceStepCallback = function () use ($serverExpired): int {
        if ($serverExpired) {
            return 2;
        }

        $permissionPosted = collect(Http::recorded())
            ->contains(fn (array $pair): bool => $pair[0]->url() === 'https://keystone.test/api/companion/runs/72/permissions');

        return $permissionPosted ? 120 : 2;
    };

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => 202, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 72], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/202/claim' => Http::response([
            'job' => ['id' => 202, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 72], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/72' => Http::response([
            'run' => [
                'id' => 72,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-72',
                'prompt' => 'Wait for timeout',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/72/permissions' => Http::response([
            'permission' => ['id' => 902, 'acp_request_id' => 'perm-req-1', 'status' => 'pending'],
        ], 201),
        'https://keystone.test/api/companion/runs/72/permissions/decisions' => function () use ($serverExpired) {
            $permissionPosted = collect(Http::recorded())
                ->contains(fn (array $pair): bool => $pair[0]->url() === 'https://keystone.test/api/companion/runs/72/permissions');

            if ($serverExpired && $permissionPosted) {
                return Http::response([
                    'cancel_requested' => false,
                    'decisions' => [
                        [
                            'id' => 902,
                            'acp_request_id' => 'perm-req-1',
                            'status' => 'expired',
                            'chosen_option_id' => null,
                        ],
                    ],
                ], 200);
            }

            return Http::response(['cancel_requested' => false, 'decisions' => []], 200);
        },
        'https://keystone.test/api/companion/runs/72/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/72/waiting' => Http::response([
            'run' => ['id' => 72, 'status' => 'waiting_for_user', 'waiting_since' => '2026-11-30T21:05:00+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/72/replies' => Http::response([
            'message' => 'Closed.',
        ], 404),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $permissionResponses = collect(($this->readLog)())
        ->where('event', 'received')
        ->pluck('message')
        ->filter(fn (array $msg): bool => ! isset($msg['method']) && ($msg['id'] ?? null) === 'perm-req-1')
        ->values();

    expect($permissionResponses)->toHaveCount(1)
        ->and($permissionResponses->first()['result']['outcome'])->toBe([
            'outcome' => 'selected',
            'optionId' => 'deny',
        ]);
})->with([
    'server expired' => [true],
    'local 300s timeout' => [false],
]);

it('cancels pending permissions and sends session/cancel when cancel_requested is true', function (): void {
    ($this->installAgy)('cancel_during_permission');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response([
            'heartbeat_interval' => 15,
            'jobs' => [
                ['id' => 203, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 73], 'status' => 'pending'],
            ],
        ], 200),
        'https://keystone.test/api/companion/jobs/203/claim' => Http::response([
            'job' => ['id' => 203, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 73], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/73' => Http::response([
            'run' => [
                'id' => 73,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-73',
                'prompt' => 'Cancel while awaiting approval',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/73/permissions' => Http::response([
            'permission' => ['id' => 903, 'acp_request_id' => 'perm-req-1', 'status' => 'pending'],
        ], 201),
        'https://keystone.test/api/companion/runs/73/permissions/decisions' => function () {
            $permissionPosted = collect(Http::recorded())
                ->contains(fn (array $pair): bool => $pair[0]->url() === 'https://keystone.test/api/companion/runs/73/permissions');

            return Http::response([
                'cancel_requested' => $permissionPosted,
                'decisions' => [],
            ], 200);
        },
        'https://keystone.test/api/companion/runs/73/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/73/finish' => Http::response([
            'run' => ['id' => 73, 'status' => 'cancelled'],
        ], 200),
        'https://keystone.test/api/companion/jobs/203/fail' => Http::response([
            'job' => ['id' => 203, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $received = collect(($this->readLog)())
        ->where('event', 'received')
        ->pluck('message');

    $permResponse = $received->first(fn (array $msg): bool => ! isset($msg['method']) && ($msg['id'] ?? null) === 'perm-req-1');
    $cancelNotification = $received->first(fn (array $msg): bool => ($msg['method'] ?? null) === 'session/cancel');

    expect($permResponse['result']['outcome'])->toBe(['outcome' => 'cancelled'])
        ->and($cancelNotification)->not->toBeNull();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/73/finish' && $request['status'] === 'cancelled');
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/203/fail');
});

it('stops the agent process and finishes as cancelled after the 10s grace window if session/cancel is ignored', function (): void {
    ($this->installAgy)('hang_on_cancel');
    $this->stepAdvanceSeconds = 4;

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response([
            'heartbeat_interval' => 15,
            'jobs' => [
                ['id' => 204, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 74], 'status' => 'pending'],
            ],
        ], 200),
        'https://keystone.test/api/companion/jobs/204/claim' => Http::response([
            'job' => ['id' => 204, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 74], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/74' => Http::response([
            'run' => [
                'id' => 74,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-74',
                'prompt' => 'Hang after cancel',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/74/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/74/permissions/decisions' => Http::response([
            'cancel_requested' => true,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/74/finish' => Http::response([
            'run' => ['id' => 74, 'status' => 'cancelled'],
        ], 200),
        'https://keystone.test/api/companion/jobs/204/fail' => Http::response([
            'job' => ['id' => 204, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $cancelNotification = collect(($this->readLog)())
        ->where('event', 'received')
        ->pluck('message')
        ->first(fn (array $msg): bool => ($msg['method'] ?? null) === 'session/cancel');

    expect($cancelNotification)->not->toBeNull();

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/runs/74/finish'
            && $request['status'] === 'cancelled'
            && $request['stop_reason'] === 'cancelled';
    });
});

it('caps unified diff at 256 KB when finishing large edits while keeping the commit and worktree intact', function (): void {
    ($this->installAgy)('large_diff', 'big-output.txt');

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response([
            'heartbeat_interval' => 15,
            'jobs' => [
                ['id' => 205, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 75], 'status' => 'pending'],
            ],
        ], 200),
        'https://keystone.test/api/companion/jobs/205/claim' => Http::response([
            'job' => ['id' => 205, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 75], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/75' => Http::response([
            'run' => [
                'id' => 75,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-75',
                'prompt' => 'Generate large output',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/75/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/75/permissions/decisions' => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/75/waiting' => Http::response([
            'run' => ['id' => 75, 'status' => 'waiting_for_user', 'waiting_since' => '2026-11-30T21:00:05+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/75/replies' => Http::response([
            'cancel_requested' => true,
            'replies' => [],
        ], 200),
        'https://keystone.test/api/companion/runs/75/finish' => Http::response([
            'run' => ['id' => 75, 'status' => 'cancelled'],
        ], 200),
        'https://keystone.test/api/companion/jobs/205/fail' => Http::response([
            'job' => ['id' => 205, 'status' => 'failed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/runs/75/finish'
            && $request['status'] === 'cancelled'
            && ($request['diff_stat']['files'] ?? null) === 1
            && ($request['diff_stat']['insertions'] ?? null) === 9000
            && strlen((string) $request['diff']) <= 262144
            && strlen((string) $request['diff']) > 200000;
    });

    $worktreePath = $this->dataDir.'/worktrees/run-75';
    expect(is_dir($worktreePath))->toBeTrue();

    $commitSubject = trim((new Process(['git', '-C', $worktreePath, 'log', '-1', '--pretty=%s']))->mustRun()->getOutput());
    expect($commitSubject)->toBe('chore(keystone): agent run 75');
});

it('polls run decisions every 500 ms while a permission is pending, reverts to 2 s after decision, and applies the decision once', function (string $decisionStatus, ?string $optionId): void {
    $finishFile = $this->dataDir.'/finish-run.flag';
    ($this->installAgy)('permission', finishFile: $finishFile);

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
                    ['id' => 206, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 76], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/206/claim' => Http::response([
            'job' => ['id' => 206, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 76], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/76' => Http::response([
            'run' => [
                'id' => 76,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-76',
                'prompt' => 'Wait for fast permission poll',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/76/permissions' => function () use (&$permissionPostedAt) {
            $permissionPostedAt = $this->clock->now();

            return Http::response([
                'permission' => ['id' => 910, 'acp_request_id' => 'perm-req-1', 'status' => 'pending'],
            ], 201);
        },
        'https://keystone.test/api/companion/runs/76/permissions/decisions' => function () use (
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
                        'id' => 910,
                        'acp_request_id' => 'perm-req-1',
                        'status' => $decisionStatus,
                        'chosen_option_id' => $optionId,
                    ],
                ],
            ], 200);
        },
        'https://keystone.test/api/companion/runs/76/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/76/waiting' => Http::response([
            'run' => ['id' => 76, 'status' => 'waiting_for_user', 'waiting_since' => '2026-11-30T21:00:05+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/76/replies' => Http::response([
            'message' => 'Closed.',
        ], 404),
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

    $permissionResponses = collect(($this->readLog)())
        ->where('event', 'received')
        ->pluck('message')
        ->filter(fn (array $msg): bool => ! isset($msg['method']) && ($msg['id'] ?? null) === 'perm-req-1')
        ->values();

    expect($permissionResponses)->toHaveCount(1);
})->with([
    'allowed decision' => ['allowed', 'allow'],
    'expired decision' => ['expired', null],
]);

it('keeps the 2 s decision poll interval on active agent runs when no permission is pending', function (): void {
    $finishFile = $this->dataDir.'/finish-wait-run.flag';
    ($this->installAgy)('wait_file', finishFile: $finishFile);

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
                    ['id' => 207, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 77], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        'https://keystone.test/api/companion/jobs/207/claim' => Http::response([
            'job' => ['id' => 207, 'type' => 'agent_run', 'payload' => ['agent_run_id' => 77], 'status' => 'claimed'],
        ], 200),
        'https://keystone.test/api/companion/runs/77' => Http::response([
            'run' => [
                'id' => 77,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => 'keystone/run-77',
                'prompt' => 'Run without permission requests',
            ],
        ], 200),
        'https://keystone.test/api/companion/runs/77/permissions/decisions' => function () use (&$decisionPollTimes) {
            $decisionPollTimes[] = $this->clock->now();

            return Http::response(['cancel_requested' => false, 'decisions' => []], 200);
        },
        'https://keystone.test/api/companion/runs/77/events' => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        'https://keystone.test/api/companion/runs/77/waiting' => Http::response([
            'run' => ['id' => 77, 'status' => 'waiting_for_user', 'waiting_since' => '2026-11-30T21:00:07+00:00'],
        ], 200),
        'https://keystone.test/api/companion/runs/77/replies' => Http::response([
            'message' => 'Closed.',
        ], 404),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    expect(count($decisionPollTimes))->toBeGreaterThanOrEqual(2);

    for ($i = 1; $i < count($decisionPollTimes); $i++) {
        expect((int) $decisionPollTimes[$i - 1]->diffInMilliseconds($decisionPollTimes[$i]))->toBe(2000);
    }
});
