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
    $this->app->instance(Clock::class, $clock);

    $this->sleeper = new class($clock) implements Sleeper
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
            $this->clock->advanceMilliseconds($milliseconds);
        }
    };
    $this->app->instance(Sleeper::class, $this->sleeper);
});

afterEach(function (): void {
    removeTempTestDir($this->configDir ?? null);
    removeTempTestDir($this->fakeBinDir ?? null);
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
