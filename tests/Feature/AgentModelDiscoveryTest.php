<?php

use App\Contracts\Clock;
use App\Contracts\Sleeper;
use App\Data\CompanionConfigData;
use App\Enums\AgentCli;
use App\Services\AgentDetector;
use App\Services\AgentModelDiscovery;
use App\Services\ConfigStore;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->configDir = createTempTestDir('keystone-companion-models-cfg');
    $this->dataDir = createTempTestDir('keystone-companion-models-data');
    $this->fakeBinDir = createTempTestDir('keystone-companion-models-bin');
    $this->logFile = $this->dataDir.'/acp-log.jsonl';

    $store = new ConfigStore($this->configDir, $this->dataDir);
    $store->save(new CompanionConfigData(
        server: 'https://keystone.test',
        token: 'kc_models_device_token_12345',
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
            $this->testCase->clock->advanceSeconds(2);
        }
    });

    $this->installAgy = function (string $scenario, array $extraEnv = []): void {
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
});

it('learns antigravity models in a temp dir at daemon start without blocking heartbeats and sends them in the next heartbeat', function (): void {
    ($this->installAgy)('success', [
        'FAKE_ACP_MODELS' => json_encode([
            'currentModelId' => 'gemini-4-neon-high',
            'availableModels' => [
                ['modelId' => 'gemini-4-neon-high', 'name' => 'Gemini 4 Neon (High)'],
                ['modelId' => 'gemini-4-neon-low', 'name' => 'Gemini 4 Neon (Low)'],
            ],
        ], JSON_THROW_ON_ERROR),
    ]);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response([
            'heartbeat_interval' => 15,
            'jobs' => [],
        ], 200),
        'https://keystone.test/api/companion/jobs' => Http::response([
            'poll_interval' => 3,
            'jobs' => [],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 2])->assertExitCode(0);

    $heartbeats = collect(Http::recorded())
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/heartbeat')
        ->values();

    expect($heartbeats)->toHaveCount(2);

    // First heartbeat is never blocked waiting on model discovery.
    expect($heartbeats[0]['agents'])->toBe([
        ['name' => AgentCli::Antigravity->value, 'version' => '1.5.20', 'capabilities' => ['ask']],
    ]);

    // Second heartbeat includes the learned models and current_model_id.
    expect($heartbeats[1]['agents'])->toBe([
        [
            'name' => AgentCli::Antigravity->value,
            'version' => '1.5.20',
            'models' => [
                ['id' => 'gemini-4-neon-high', 'name' => 'Gemini 4 Neon (High)'],
                ['id' => 'gemini-4-neon-low', 'name' => 'Gemini 4 Neon (Low)'],
            ],
            'current_model_id' => 'gemini-4-neon-high',
            'capabilities' => ['ask'],
        ],
    ]);

    $logEntries = ($this->readLog)();
    $started = collect($logEntries)->where('event', 'started')->values();
    $methods = collect($logEntries)->where('event', 'received')->pluck('message.method')->filter()->values()->all();

    expect($started)->toHaveCount(1)
        ->and($started[0]['cwd'])->toContain('keystone-model-probe-')
        ->and($methods)->toBe(['initialize', 'session/new']);
});

it('refreshes learned models at most once per hour', function (): void {
    expect(AgentModelDiscovery::REFRESH_INTERVAL_SECONDS)->toBe(3600);

    ($this->installAgy)('success', [
        'FAKE_ACP_MODELS' => json_encode([
            'currentModelId' => 'gemini-4-neon-high',
            'availableModels' => [
                ['modelId' => 'gemini-4-neon-high', 'name' => 'Gemini 4 Neon (High)'],
            ],
        ], JSON_THROW_ON_ERROR),
    ]);

    $discovery = $this->app->make(AgentModelDiscovery::class);
    $agents = $this->app->make(AgentDetector::class)->detect();

    $discovery->maybeStartProbe($agents);
    for ($i = 0; $i < 20 && $discovery->isProbing(); $i++) {
        usleep(15_000);
        $discovery->pump();
    }

    expect($discovery->isProbing())->toBeFalse()
        ->and($discovery->enrichDetectedAgents($agents)[0]->toPayload()['models'] ?? null)->toBe([
            ['id' => 'gemini-4-neon-high', 'name' => 'Gemini 4 Neon (High)'],
        ]);

    // 30 minutes later: must NOT re-probe.
    $this->clock->advanceSeconds(1800);
    $discovery->maybeStartProbe($agents);
    expect($discovery->isProbing())->toBeFalse();
    expect(collect(($this->readLog)())->where('event', 'started'))->toHaveCount(1);

    // After full 1 hour (3600s total): MUST re-probe.
    $this->clock->advanceSeconds(1800);
    $discovery->maybeStartProbe($agents);
    expect($discovery->isProbing())->toBeTrue();

    for ($i = 0; $i < 20 && $discovery->isProbing(); $i++) {
        usleep(15_000);
        $discovery->pump();
    }

    expect($discovery->isProbing())->toBeFalse();
    expect(collect(($this->readLog)())->where('event', 'started'))->toHaveCount(2);
});

it('omits models and never blocks heartbeats when the throwaway probe fails or hangs', function (array $extraEnv): void {
    ($this->installAgy)('success', $extraEnv);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response([
            'heartbeat_interval' => 15,
            'jobs' => [],
        ], 200),
        'https://keystone.test/api/companion/jobs' => Http::response([
            'poll_interval' => 3,
            'jobs' => [],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 2])->assertExitCode(0);

    $heartbeats = collect(Http::recorded())
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/heartbeat')
        ->values();

    expect($heartbeats)->toHaveCount(2);

    foreach ($heartbeats as $heartbeat) {
        $agent = $heartbeat['agents'][0];
        expect($agent)->toBe([
            'name' => AgentCli::Antigravity->value,
            'version' => '1.5.20',
            'capabilities' => ['ask'],
        ])
            ->and(array_key_exists('models', $agent))->toBeFalse()
            ->and(array_key_exists('current_model_id', $agent))->toBeFalse();
    }
})->with([
    'probe crashes on startup' => [['FAKE_ACP_CRASH_ON_PROBE' => '1']],
    'probe hangs on session/new' => [['FAKE_ACP_HANG_ON_PROBE' => '1']],
]);

it('learns claude-code models and effort from its ACP config options and sends them in the heartbeat', function (): void {
    file_put_contents($this->fakeBinDir.'/claude', "#!/bin/sh\necho '2.1.341 (Claude Code)'\nexit 0\n");
    chmod($this->fakeBinDir.'/claude', 0755);

    ($this->installAgy)('success');

    $fixture = realpath(__DIR__.'/../Fixtures/fake-acp-agent.php');
    $configOptions = json_encode([
        [
            'id' => 'model',
            'name' => 'Model',
            'category' => 'model',
            'type' => 'select',
            'currentValue' => 'opus',
            'options' => [
                ['value' => 'opus', 'name' => 'Opus 5.5'],
                ['value' => 'haiku', 'name' => 'Haiku 5.5'],
            ],
        ],
        [
            'id' => 'effort',
            'name' => 'Effort',
            'category' => 'thought_level',
            'type' => 'select',
            'currentValue' => 'medium',
            'options' => [
                ['value' => 'low', 'name' => 'Low'],
                ['value' => 'medium', 'name' => 'Medium'],
                ['value' => 'high', 'name' => 'High'],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $adapterScript = "#!/bin/sh\n"
        ."FAKE_ACP_SCENARIO='success' FAKE_ACP_LOG=".escapeshellarg($this->logFile)
        .' FAKE_ACP_CONFIG_OPTIONS='.escapeshellarg($configOptions).' '
        .'exec '.escapeshellarg(PHP_BINARY).' '.escapeshellarg((string) $fixture)." \"\$@\"\n";
    file_put_contents($this->fakeBinDir.'/claude-agent-acp', $adapterScript);
    chmod($this->fakeBinDir.'/claude-agent-acp', 0755);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response([
            'heartbeat_interval' => 15,
            'jobs' => [],
        ], 200),
        'https://keystone.test/api/companion/jobs' => Http::response([
            'poll_interval' => 3,
            'jobs' => [],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 3])->assertExitCode(0);

    $heartbeats = collect(Http::recorded())
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/heartbeat')
        ->values();

    expect($heartbeats->last()['agents'])->toContain([
        'name' => AgentCli::ClaudeCode->value,
        'version' => '2.1.341',
        'models' => [
            ['id' => 'opus', 'name' => 'Opus 5.5'],
            ['id' => 'haiku', 'name' => 'Haiku 5.5'],
        ],
        'current_model_id' => 'opus',
        'efforts' => [
            ['id' => 'low', 'name' => 'Low'],
            ['id' => 'medium', 'name' => 'Medium'],
            ['id' => 'high', 'name' => 'High'],
        ],
        'current_effort_id' => 'medium',
        'capabilities' => ['ask'],
    ]);
});

it('probes OpenCode and sends discovered models without effort in the next heartbeat', function (): void {
    $fixture = realpath(__DIR__.'/../Fixtures/fake-acp-agent.php');
    $configOptions = json_encode([
        [
            'id' => 'model',
            'name' => 'Model',
            'category' => 'model',
            'type' => 'select',
            'currentValue' => 'opencode/big-pickle',
            'options' => [
                ['value' => 'opencode/big-pickle', 'name' => 'Big Pickle'],
                ['value' => 'opencode/grok-code', 'name' => 'Grok Code'],
            ],
        ],
        [
            'id' => 'mode',
            'name' => 'Mode',
            'category' => 'mode',
            'type' => 'select',
            'currentValue' => 'gentle-orchestrator',
            'options' => [
                ['value' => 'gentle-orchestrator', 'name' => 'gentle-orchestrator'],
                ['value' => 'build', 'name' => 'build'],
                ['value' => 'plan', 'name' => 'plan'],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $opencodeScript = "#!/bin/sh\n"
        ."if [ \"\$1\" = \"--version\" ]; then\n"
        ."  echo '1.19.6'\n"
        ."  exit 0\n"
        ."fi\n"
        ."FAKE_ACP_SCENARIO='success' FAKE_ACP_LOG=".escapeshellarg($this->logFile)
        .' FAKE_ACP_CONFIG_OPTIONS='.escapeshellarg($configOptions).' '
        .'exec '.escapeshellarg(PHP_BINARY).' '.escapeshellarg((string) $fixture)." \"\$@\"\n";
    file_put_contents($this->fakeBinDir.'/opencode', $opencodeScript);
    chmod($this->fakeBinDir.'/opencode', 0755);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response([
            'heartbeat_interval' => 15,
            'jobs' => [],
        ], 200),
        'https://keystone.test/api/companion/jobs' => Http::response([
            'poll_interval' => 3,
            'jobs' => [],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 2])->assertExitCode(0);

    $heartbeats = collect(Http::recorded())
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/heartbeat')
        ->values();

    expect($heartbeats)->toHaveCount(2);

    $secondAgents = collect($heartbeats[1]['agents']);
    $opencodeAgent = $secondAgents->firstWhere('name', 'opencode');

    expect($opencodeAgent)->toBe([
        'name' => 'opencode',
        'version' => '1.19.6',
        'models' => [
            ['id' => 'opencode/big-pickle', 'name' => 'Big Pickle'],
            ['id' => 'opencode/grok-code', 'name' => 'Grok Code'],
        ],
        'current_model_id' => 'opencode/big-pickle',
        'capabilities' => ['ask'],
    ]);

    $started = collect(($this->readLog)())->where('event', 'started')->values();
    expect($started)->toHaveCount(1)
        ->and($started[0]['argv'])->toBe(['acp'])
        ->and($started[0]['cwd'])->toContain('keystone-model-probe-');
});

it('learns codex models from the model config option and effort from reasoning_effort, not the combined models list', function (): void {
    file_put_contents($this->fakeBinDir.'/codex', "#!/bin/sh\necho 'codex-cli 0.177.4'\nexit 0\n");
    chmod($this->fakeBinDir.'/codex', 0755);

    $fixture = realpath(__DIR__.'/../Fixtures/fake-acp-agent.php');
    $combinedModels = json_encode([
        'currentModelId' => 'gpt-6-luna[medium]',
        'availableModels' => [
            ['modelId' => 'gpt-6-luna[low]', 'name' => '6 Luna low'],
            ['modelId' => 'gpt-6-luna[medium]', 'name' => '6 Luna medium'],
        ],
    ], JSON_THROW_ON_ERROR);
    $configOptions = json_encode([
        [
            'id' => 'model',
            'name' => 'Model',
            'category' => 'model',
            'type' => 'select',
            'currentValue' => 'gpt-6-luna',
            'options' => [
                ['value' => 'gpt-6-luna', 'name' => '6 Luna'],
                ['value' => 'gpt-5.6-luna', 'name' => '5.6 Luna'],
            ],
        ],
        [
            'id' => 'reasoning_effort',
            'name' => 'Reasoning effort',
            'category' => 'thought_level',
            'type' => 'select',
            'currentValue' => 'medium',
            'options' => [
                ['value' => 'low', 'name' => 'Low'],
                ['value' => 'medium', 'name' => 'Medium'],
                ['value' => 'high', 'name' => 'High'],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $adapterScript = "#!/bin/sh\n"
        ."FAKE_ACP_SCENARIO='success' FAKE_ACP_LOG=".escapeshellarg($this->logFile)
        .' FAKE_ACP_MODELS='.escapeshellarg($combinedModels)
        .' FAKE_ACP_CONFIG_OPTIONS='.escapeshellarg($configOptions).' '
        .'exec '.escapeshellarg(PHP_BINARY).' '.escapeshellarg((string) $fixture)." \"\$@\"\n";
    file_put_contents($this->fakeBinDir.'/codex-acp', $adapterScript);
    chmod($this->fakeBinDir.'/codex-acp', 0755);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response([
            'heartbeat_interval' => 15,
            'jobs' => [],
        ], 200),
        'https://keystone.test/api/companion/jobs' => Http::response([
            'poll_interval' => 3,
            'jobs' => [],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 3])->assertExitCode(0);

    $heartbeats = collect(Http::recorded())
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => $request->url() === 'https://keystone.test/api/companion/heartbeat')
        ->values();

    expect($heartbeats->last()['agents'])->toContain([
        'name' => AgentCli::Codex->value,
        'version' => '0.177.4',
        'models' => [
            ['id' => 'gpt-6-luna', 'name' => '6 Luna'],
            ['id' => 'gpt-5.6-luna', 'name' => '5.6 Luna'],
        ],
        'current_model_id' => 'gpt-6-luna',
        'efforts' => [
            ['id' => 'low', 'name' => 'Low'],
            ['id' => 'medium', 'name' => 'Medium'],
            ['id' => 'high', 'name' => 'High'],
        ],
        'current_effort_id' => 'medium',
        'capabilities' => ['ask'],
    ]);
});
