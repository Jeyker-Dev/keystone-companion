<?php

use App\Contracts\Clock;
use App\Contracts\Sleeper;
use App\Data\CompanionConfigData;
use App\Services\AgentDetector;
use App\Services\ConfigStore;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->configDir = createTempTestDir('keystone-companion-jobs-poll-cfg');
    $this->fakeBinDir = createTempTestDir('keystone-companion-jobs-poll-bin');

    $store = new ConfigStore($this->configDir);
    $store->save(new CompanionConfigData('https://keystone.test', 'kc_poll_device_token_12345'));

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

    $this->sleeper = new class($this->clock) implements Sleeper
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

it('polls GET /jobs while idle honoring server poll_interval and executes jobs without waiting for heartbeat', function (): void {
    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response([
            'heartbeat_interval' => 15,
            'jobs' => [],
        ], 200),
        'https://keystone.test/api/companion/jobs' => Http::sequence()
            ->push([
                'poll_interval' => 4,
                'jobs' => [
                    [
                        'id' => 501,
                        'type' => 'ping',
                        'payload' => ['device_id' => 1],
                        'status' => 'pending',
                        'created_at' => '2026-12-02T10:00:02+00:00',
                    ],
                ],
            ], 200)
            ->whenEmpty(Http::response([
                'poll_interval' => 4,
                'jobs' => [],
            ], 200)),
        'https://keystone.test/api/companion/jobs/501/claim' => Http::response([
            'job' => [
                'id' => 501,
                'type' => 'ping',
                'payload' => ['device_id' => 1],
                'status' => 'claimed',
                'created_at' => '2026-12-02T10:00:02+00:00',
            ],
        ], 200),
        'https://keystone.test/api/companion/jobs/501/complete' => Http::response([
            'job' => ['id' => 501, 'status' => 'completed'],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 2])->assertExitCode(0);

    $jobsPolls = collect(Http::recorded())
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => $request->method() === 'GET' && $request->url() === 'https://keystone.test/api/companion/jobs')
        ->values();

    // At t=0: heartbeat. Then t=3: GET /jobs (returns poll_interval=4). Then t=7, t=11: GET /jobs. Then t=15: heartbeat.
    expect($jobsPolls)->toHaveCount(3)
        ->and($this->sleeper->sleptSeconds)->toBe([3, 4, 4, 4]);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/501/claim');
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/jobs/501/complete');
});

it('backs off on 429 and 5xx from GET /jobs like heartbeat and resets backoff after recovery', function (int $errorStatus): void {
    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response([
            'heartbeat_interval' => 15,
            'jobs' => [],
        ], 200),
        'https://keystone.test/api/companion/jobs' => Http::sequence()
            ->push(['message' => 'Error'], $errorStatus)
            ->push(['message' => 'Error again'], $errorStatus)
            ->push(['poll_interval' => 3, 'jobs' => []], 200)
            ->whenEmpty(Http::response(['poll_interval' => 3, 'jobs' => []], 200)),
    ]);

    $this->artisan('run', ['--max-cycles' => 3])->assertExitCode(0);

    // t=0: HB1 -> sleep 3 -> t=3: poll1 (err -> backoff 5s -> t=8) -> sleep 5
    // t=8: poll2 (err -> backoff 10s -> t=18), sleep to min(t=15 HB2, t=18) = 7s -> t=15: HB2 (sets nextJobsPollAt=t+3=18)
    // t=15 -> sleep 3 -> t=18: poll3 (200 OK -> resets backoff, next=t+3) -> ... -> t=30: HB3
    expect($this->sleeper->sleptSeconds)->toContain(5)
        ->and($this->sleeper->sleptSeconds)->toContain(7);

    $jobsPolls = collect(Http::recorded())
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => $request->method() === 'GET' && $request->url() === 'https://keystone.test/api/companion/jobs');

    expect($jobsPolls->count())->toBeGreaterThanOrEqual(3);
})->with([
    '429 rate limited' => [429],
    '503 service unavailable' => [503],
]);
