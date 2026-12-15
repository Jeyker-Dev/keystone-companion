<?php

use App\Contracts\Clock;
use App\Contracts\Sleeper;
use App\Services\AgentDetector;
use App\Services\ConfigStore;
use App\Services\WorktreeSetupRunner;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->configDir = createTempTestDir('keystone-companion-setup-run-cfg');
    $this->dataDir = createTempTestDir('keystone-companion-setup-run-data');
    $this->fakeBinDir = createTempTestDir('keystone-companion-setup-run-bin');
    $this->repoDir = createTempTestDir('keystone-companion-setup-run-repo');
    $this->logFile = $this->dataDir.'/timeline.jsonl';

    $this->originalPath = getenv('PATH');
    $this->originalUnrelated = getenv('KEYSTONE_TEST_UNRELATED_SECRET');
    $this->originalComposerHome = getenv('COMPOSER_HOME');

    putenv('PATH='.$this->fakeBinDir.PATH_SEPARATOR.($this->originalPath ?: ''));

    (new Process(['git', 'init', '-b', 'main', $this->repoDir]))->mustRun();
    (new Process(['git', '-C', $this->repoDir, 'config', 'user.email', 'test@example.com']))->mustRun();
    (new Process(['git', '-C', $this->repoDir, 'config', 'user.name', 'Test User']))->mustRun();
    file_put_contents($this->repoDir.'/README.md', "# Demo\n");
    (new Process(['git', '-C', $this->repoDir, 'add', 'README.md']))->mustRun();
    (new Process(['git', '-C', $this->repoDir, 'commit', '-m', 'Initial commit']))->mustRun();

    $store = new ConfigStore($this->configDir, $this->dataDir);
    $this->app->instance(ConfigStore::class, $store);
    $this->app->instance(AgentDetector::class, new AgentDetector($this->fakeBinDir));

    $this->clock = new class implements Clock
    {
        public CarbonImmutable $current;

        public function __construct()
        {
            $this->current = CarbonImmutable::parse('2026-12-15 12:00:00');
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
        public function __construct(private readonly object $clock) {}

        public function sleep(int $seconds, ?callable $shouldStop = null): void
        {
            $this->clock->advanceSeconds($seconds);
        }

        public function sleepMilliseconds(int $milliseconds, ?callable $shouldStop = null): void
        {
            usleep(20_000);
            $this->clock->advanceMilliseconds($milliseconds);
        }
    });

    // Install fake-setup wrapper on PATH delegating directly to tests/Fixtures/fake-setup.php without /bin/sh.
    $setupFixture = realpath(__DIR__.'/../Fixtures/fake-setup.php');
    $setupWrapper = '#!'.PHP_BINARY."\n<?php\nrequire ".var_export((string) $setupFixture, true).";\n";
    file_put_contents($this->fakeBinDir.'/fake-setup', $setupWrapper);
    chmod($this->fakeBinDir.'/fake-setup', 0755);

    // Install fake agy binary delegating to tests/Fixtures/fake-acp-agent.php.
    $acpFixture = realpath(__DIR__.'/../Fixtures/fake-acp-agent.php');
    $agyScript = "#!/bin/sh\n"
        ."if [ \"\$1\" = \"--version\" ]; then\n"
        ."  echo 'antigravity-cli 1.5.20'\n"
        ."  exit 0\n"
        ."fi\n"
        .'FAKE_ACP_SCENARIO=success '
        .'FAKE_ACP_LOG='.escapeshellarg($this->logFile).' '
        .'exec '.escapeshellarg(PHP_BINARY).' '.escapeshellarg((string) $acpFixture)." \"\$@\"\n";
    file_put_contents($this->fakeBinDir.'/agy', $agyScript);
    chmod($this->fakeBinDir.'/agy', 0755);
});

afterEach(function (): void {
    if ($this->originalPath === false) {
        putenv('PATH');
    } else {
        putenv('PATH='.$this->originalPath);
    }

    if ($this->originalUnrelated === false) {
        putenv('KEYSTONE_TEST_UNRELATED_SECRET');
    } else {
        putenv('KEYSTONE_TEST_UNRELATED_SECRET='.$this->originalUnrelated);
    }

    if ($this->originalComposerHome === false) {
        putenv('COMPOSER_HOME');
    } else {
        putenv('COMPOSER_HOME='.$this->originalComposerHome);
    }

    removeTempTestDir($this->configDir ?? null);
    removeTempTestDir($this->dataDir ?? null);
    removeTempTestDir($this->fakeBinDir ?? null);
    removeTempTestDir($this->repoDir ?? null);
});

function writeSetupTestConfig(string $configPath, string $repoDir, ?array $setup = null): void
{
    $payload = [
        'server' => 'https://keystone.test',
        'token' => 'kc_setup_run_token_12345',
        'links' => ['7' => realpath($repoDir)],
    ];

    if ($setup !== null) {
        $payload['setup'] = $setup;
    }

    $configDir = dirname($configPath);
    if (! is_dir($configDir)) {
        mkdir($configDir, 0700, true);
    }
    file_put_contents($configPath, json_encode($payload, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    chmod($configPath, 0600);
}

function fakeRunLifecycleHttp(int $runId, int $jobId): void
{
    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::sequence()
            ->push([
                'heartbeat_interval' => 15,
                'jobs' => [
                    ['id' => $jobId, 'type' => 'agent_run', 'payload' => ['agent_run_id' => $runId], 'status' => 'pending'],
                ],
            ], 200)
            ->whenEmpty(Http::response(['heartbeat_interval' => 15, 'jobs' => []], 200)),
        "https://keystone.test/api/companion/jobs/{$jobId}/claim" => Http::response([
            'job' => ['id' => $jobId, 'type' => 'agent_run', 'payload' => ['agent_run_id' => $runId], 'status' => 'claimed'],
        ], 200),
        "https://keystone.test/api/companion/runs/{$runId}" => Http::response([
            'run' => [
                'id' => $runId,
                'agent' => 'antigravity',
                'status' => 'pending',
                'project_id' => 7,
                'branch_name' => "keystone/run-{$runId}",
                'prompt' => 'Work with setup',
            ],
        ], 200),
        "https://keystone.test/api/companion/runs/{$runId}/events" => Http::response([
            'appended' => 1,
            'last_sequence' => 1,
            'run_status' => 'running',
        ], 201),
        "https://keystone.test/api/companion/runs/{$runId}/permissions/decisions" => Http::response([
            'cancel_requested' => false,
            'decisions' => [],
        ], 200),
        "https://keystone.test/api/companion/runs/{$runId}/waiting" => Http::response([
            'run' => ['id' => $runId, 'status' => 'waiting_for_user', 'waiting_since' => '2026-12-15T12:00:01+00:00'],
        ], 200),
        "https://keystone.test/api/companion/runs/{$runId}/replies" => Http::response([
            'cancel_requested' => true,
            'replies' => [],
        ], 200),
        "https://keystone.test/api/companion/runs/{$runId}/finish" => Http::response([
            'run' => ['id' => $runId, 'status' => 'cancelled'],
        ], 200),
        "https://keystone.test/api/companion/jobs/{$jobId}/fail" => Http::response([
            'job' => ['id' => $jobId, 'status' => 'failed'],
        ], 200),
    ]);
}

function readTimelineEntries(string $logFile): array
{
    if (! is_file($logFile)) {
        return [];
    }

    $lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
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
}

it('runs setup in the worktree cwd before the agent starts', function (): void {
    file_put_contents($this->repoDir.'/.env', "APP_KEY=secret\n");
    $markerFile = $this->dataDir.'/setup-marker.json';
    writeSetupTestConfig(app(ConfigStore::class)->path(), $this->repoDir, [
        '7' => ['fake-setup', "--marker={$markerFile}", "--log={$this->logFile}", '--extra=yes'],
    ]);
    fakeRunLifecycleHttp(901, 201);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $expectedWorktree = $this->dataDir.'/worktrees/run-901';
    expect(is_file($markerFile))->toBeTrue()
        ->and(is_file($expectedWorktree.'/.env'))->toBeFalse();

    $marker = json_decode((string) file_get_contents($markerFile), true, 512, JSON_THROW_ON_ERROR);
    expect(realpath($marker['cwd']))->toBe(realpath($expectedWorktree))
        ->and($marker['argv'])->toBe(["--marker={$markerFile}", "--log={$this->logFile}", '--extra=yes']);

    $events = collect(readTimelineEntries($this->logFile))
        ->pluck('event')
        ->values()
        ->all();

    expect($events[0] ?? null)->toBe('setup')
        ->and($events[1] ?? null)->toBe('started');
});

it('fails before the agent starts on non-zero exit with exit code in reason and truncated output in the run log only', function (): void {
    $headMarker = 'HEAD_SECRET_OUTPUT_MARKER_';
    $tailMarker = '_TAIL_LOG_MARKER';
    writeSetupTestConfig(app(ConfigStore::class)->path(), $this->repoDir, [
        '7' => [
            'fake-setup',
            '--exit=7',
            '--output-bytes=3000',
            "--head-marker={$headMarker}",
            "--tail-marker={$tailMarker}",
        ],
    ]);
    fakeRunLifecycleHttp(902, 202);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $agentStarted = collect(readTimelineEntries($this->logFile))
        ->where('event', 'started')
        ->count();
    expect($agentStarted)->toBe(0);

    Http::assertSent(function (Request $request) use ($headMarker, $tailMarker): bool {
        if ($request->url() !== 'https://keystone.test/api/companion/runs/902/finish') {
            return false;
        }

        $reason = (string) ($request['failure_reason'] ?? '');

        return $request['status'] === 'failed'
            && $reason === 'Setup command failed with exit code 7.'
            && ! str_contains($reason, $headMarker)
            && ! str_contains($reason, $tailMarker);
    });

    $runLogPath = $this->dataDir.'/logs/run-902-setup.log';
    expect(is_file($runLogPath))->toBeTrue();

    $logContent = (string) file_get_contents($runLogPath);
    expect(mb_strlen($logContent, 'UTF-8'))->toBeLessThanOrEqual(2000)
        ->and($logContent)->toContain($tailMarker)
        ->and($logContent)->not->toContain($headMarker);
});

it('stops the setup process and fails with the timeout reason when setup exceeds timeout', function (): void {
    if (class_exists(WorktreeSetupRunner::class)) {
        $this->app->instance(WorktreeSetupRunner::class, new WorktreeSetupRunner(app(ConfigStore::class), 0.2));
    }

    $pidFile = $this->dataDir.'/setup.pid';
    writeSetupTestConfig(app(ConfigStore::class)->path(), $this->repoDir, [
        '7' => ['fake-setup', '--sleep=10', "--pid-file={$pidFile}"],
    ]);
    fakeRunLifecycleHttp(903, 203);

    $startedAt = microtime(true);
    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);
    $elapsed = microtime(true) - $startedAt;

    expect($elapsed)->toBeLessThan(5.0);

    $agentStarted = collect(readTimelineEntries($this->logFile))
        ->where('event', 'started')
        ->count();
    expect($agentStarted)->toBe(0);

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/runs/903/finish'
            && $request['status'] === 'failed'
            && $request['failure_reason'] === 'Setup command timed out.';
    });

    expect(is_file($pidFile))->toBeTrue();
    $pid = (int) trim((string) file_get_contents($pidFile));
    expect($pid)->toBeGreaterThan(0);

    if (function_exists('posix_kill')) {
        usleep(50_000);
        expect(posix_kill($pid, 0))->toBeFalse();
    }
});

it('fails before the agent starts with not-found reason when the setup program is missing', function (): void {
    writeSetupTestConfig(app(ConfigStore::class)->path(), $this->repoDir, [
        '7' => ['nonexistent-setup-program-xyz', '--flag'],
    ]);
    fakeRunLifecycleHttp(904, 204);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $agentStarted = collect(readTimelineEntries($this->logFile))
        ->where('event', 'started')
        ->count();
    expect($agentStarted)->toBe(0);

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/runs/904/finish'
            && $request['status'] === 'failed'
            && $request['failure_reason'] === 'Setup command program not found.';
    });
});

it('passes only the allowlisted environment variables to the setup process', function (): void {
    putenv('KEYSTONE_TEST_UNRELATED_SECRET=do_not_leak_me');
    putenv('COMPOSER_HOME=/tmp/keystone-test-composer-home');

    $envFile = $this->dataDir.'/setup-env.json';
    writeSetupTestConfig(app(ConfigStore::class)->path(), $this->repoDir, [
        '7' => ['fake-setup', "--env-file={$envFile}"],
    ]);
    fakeRunLifecycleHttp(905, 205);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    expect(is_file($envFile))->toBeTrue();
    $childEnv = json_decode((string) file_get_contents($envFile), true, 512, JSON_THROW_ON_ERROR);

    $allowedKeys = [
        'PATH',
        'HOME',
        'LANG',
        'COMPOSER_HOME',
        'COMPOSER_CACHE_DIR',
        'PNPM_HOME',
        'NPM_CONFIG_CACHE',
    ];

    expect(array_keys($childEnv))->not->toContain('KEYSTONE_TEST_UNRELATED_SECRET')
        ->and(array_diff(array_keys($childEnv), $allowedKeys))->toBe([])
        ->and($childEnv['COMPOSER_HOME'] ?? null)->toBe('/tmp/keystone-test-composer-home');
});

it('behaves as before when no setup command is configured for the project', function (): void {
    writeSetupTestConfig(app(ConfigStore::class)->path(), $this->repoDir);
    fakeRunLifecycleHttp(906, 206);

    $this->artisan('run', ['--max-cycles' => 1])->assertExitCode(0);

    $expectedWorktree = $this->dataDir.'/worktrees/run-906';
    expect(is_dir($expectedWorktree))->toBeTrue();

    $events = collect(readTimelineEntries($this->logFile))
        ->pluck('event')
        ->values()
        ->all();

    expect($events)->toContain('started')
        ->and($events)->not->toContain('setup');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/906/waiting');
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/runs/906/finish'
        && $request['status'] === 'cancelled');
});
