<?php

use App\Contracts\ProcessRunner;
use App\Contracts\ServiceManager;
use App\Contracts\Sleeper;
use App\Contracts\Terminal;
use App\Data\CompanionConfigData;
use App\Data\ProcessResultData;
use App\Services\ConfigStore;
use App\Services\Service\SystemdUserServiceManager;
use App\Services\Service\UnsupportedServiceManager;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Input\InputInterface;

beforeEach(function (): void {
    $this->configDir = createTempTestDir('keystone-companion-pair');
    $this->tempXdg = createTempTestDir('keystone-companion-pair-xdg');
    $this->originalXdg = getenv('XDG_CONFIG_HOME');
    putenv('XDG_CONFIG_HOME='.$this->tempXdg);

    $this->app->instance(ConfigStore::class, new ConfigStore($this->configDir));
    $this->app->instance(Terminal::class, new class implements Terminal
    {
        public function isInteractiveTty(InputInterface $input): bool
        {
            return false;
        }
    });
    $this->app->instance(Sleeper::class, new class implements Sleeper
    {
        /** @var list<int> */
        public array $sleptSeconds = [];

        public function sleep(int $seconds, ?callable $shouldStop = null): void
        {
            $this->sleptSeconds[] = $seconds;
        }

        public function sleepMilliseconds(int $milliseconds, ?callable $shouldStop = null): void {}
    });
});

afterEach(function (): void {
    if ($this->originalXdg === false) {
        putenv('XDG_CONFIG_HOME');
    } else {
        putenv('XDG_CONFIG_HOME='.$this->originalXdg);
    }

    removeTempTestDir($this->configDir ?? null);
    removeTempTestDir($this->tempXdg ?? null);
});

it('completes pairing from pending to approved, formats code and URL, and saves the token with 0600 without printing it', function (): void {
    $plainToken = 'kc_super_secret_device_token_1234567890';

    Http::fake([
        'https://keystone.test/api/companion/pairings' => Http::response([
            'user_code' => 'KQ7MX4PD',
            'device_code' => 'secret-device-code-abc',
            'verification_url' => 'https://keystone.test/companion/pair',
            'expires_in' => 600,
            'interval' => 5,
        ], 201),
        'https://keystone.test/api/companion/pairings/poll' => Http::sequence()
            ->push(['status' => 'pending'], 200)
            ->push([
                'status' => 'approved',
                'token' => $plainToken,
                'device' => ['id' => 42, 'name' => 'jeyker-thinkpad'],
            ], 200),
    ]);

    $this->artisan('pair', ['--server' => 'https://keystone.test'])
        ->expectsOutputToContain('Code: KQ7M-X4PD')
        ->expectsOutputToContain('URL:  https://keystone.test/companion/pair?code=KQ7M-X4PD')
        ->expectsOutputToContain('Paired successfully')
        ->doesntExpectOutputToContain($plainToken)
        ->assertExitCode(0);

    $store = app(ConfigStore::class);
    $saved = $store->load();

    expect($saved)->not->toBeNull()
        ->and($saved->server)->toBe('https://keystone.test')
        ->and($saved->token)->toBe($plainToken);

    if (PHP_OS_FAMILY !== 'Windows') {
        expect(fileperms($store->path()) & 0777)->toBe(0600);
    }

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/pairings'
            && filled($request['name'])
            && filled($request['platform'])
            && filled($request['version']);
    });
});

it('exits non-zero and saves no token when pairing is denied or expired', function (string $terminalStatus, string $expectedMessage): void {
    Http::fake([
        'https://keystone.test/api/companion/pairings' => Http::response([
            'user_code' => 'R4T8W2ZN',
            'device_code' => 'secret-device-code-xyz',
            'verification_url' => 'https://keystone.test/companion/pair',
            'expires_in' => 600,
            'interval' => 5,
        ], 201),
        'https://keystone.test/api/companion/pairings/poll' => Http::response([
            'status' => $terminalStatus,
        ], 200),
    ]);

    $this->artisan('pair', ['--server' => 'https://keystone.test'])
        ->expectsOutputToContain($expectedMessage)
        ->assertExitCode(1);

    expect(app(ConfigStore::class)->load())->toBeNull();
})->with([
    'denied' => ['denied', 'denied'],
    'expired' => ['expired', 'expired'],
]);

it('refuses to pair again if already paired unless --force is passed', function (): void {
    $store = app(ConfigStore::class);
    $store->save(new CompanionConfigData('https://keystone.test', 'kc_existing_token'));

    $this->artisan('pair', ['--server' => 'https://keystone.test'])
        ->expectsOutputToContain('already paired')
        ->assertExitCode(1);

    Http::assertNothingSent();

    Http::fake([
        'https://keystone.test/api/companion/pairings' => Http::response([
            'user_code' => 'M9P2K7QX',
            'device_code' => 'device-code-force',
            'verification_url' => 'https://keystone.test/companion/pair',
            'expires_in' => 600,
            'interval' => 5,
        ], 201),
        'https://keystone.test/api/companion/pairings/poll' => Http::response([
            'status' => 'approved',
            'token' => 'kc_replacement_token',
            'device' => ['id' => 9, 'name' => 'laptop'],
        ], 200),
    ]);

    $this->artisan('pair', ['--server' => 'https://keystone.test', '--force' => true])
        ->assertExitCode(0);

    expect($store->load()?->token)->toBe('kc_replacement_token');
});

it('keeps polling after a transient network error and still completes pairing', function (): void {
    Http::fake([
        'https://keystone.test/api/companion/pairings' => Http::response([
            'user_code' => 'KQ7MX4PD',
            'device_code' => 'secret-device-code-abc',
            'verification_url' => 'https://keystone.test/companion/pair',
            'expires_in' => 600,
            'interval' => 5,
        ], 201),
        'https://keystone.test/api/companion/pairings/poll' => Http::sequence()
            ->pushFailedConnection()
            ->push(['status' => 'approved', 'token' => 'kc_transient_retry_token_123', 'device_name' => 'thinkpad'], 200),
    ]);

    $this->artisan('pair', ['--server' => 'https://keystone.test'])
        ->expectsOutputToContain('Keystone is unreachable, retrying')
        ->expectsOutputToContain('Paired successfully')
        ->assertExitCode(0);

    expect(file_exists($this->configDir.'/config.json'))->toBeTrue();
});

it('prompts to install service on interactive TTY and installs on yes', function (): void {
    Http::fake([
        'https://keystone.test/api/companion/pairings' => Http::response([
            'user_code' => 'KQ7MX4PD',
            'device_code' => 'secret-device-code-abc',
            'verification_url' => 'https://keystone.test/companion/pair',
            'expires_in' => 600,
            'interval' => 5,
        ], 201),
        'https://keystone.test/api/companion/pairings/poll' => Http::response([
            'status' => 'approved',
            'token' => 'kc_interactive_yes_token_1234',
            'device' => ['id' => 42, 'name' => 'jeyker-thinkpad'],
        ], 200),
    ]);

    $runner = new class implements ProcessRunner
    {
        /** @var list<list<string>> */
        public array $commands = [];

        public function run(array $command): ProcessResultData
        {
            $this->commands[] = $command;

            return new ProcessResultData(0);
        }
    };

    $this->app->instance(Terminal::class, new class implements Terminal
    {
        public function isInteractiveTty(InputInterface $input): bool
        {
            return true;
        }
    });
    $this->app->instance(ServiceManager::class, new SystemdUserServiceManager($runner));

    $this->artisan('pair', ['--server' => 'https://keystone.test'])
        ->expectsConfirmation('Start Keystone Companion automatically when you log in?', 'yes')
        ->expectsOutputToContain('Paired successfully')
        ->assertExitCode(0);

    expect(is_file($this->tempXdg.'/systemd/user/keystone-companion.service'))->toBeTrue()
        ->and($runner->commands)->toBe([
            ['systemctl', '--user', 'daemon-reload'],
            ['systemctl', '--user', 'enable', '--now', 'keystone-companion.service'],
        ]);
});

it('prints service install hint when user declines the interactive prompt', function (): void {
    Http::fake([
        'https://keystone.test/api/companion/pairings' => Http::response([
            'user_code' => 'KQ7MX4PD',
            'device_code' => 'secret-device-code-abc',
            'verification_url' => 'https://keystone.test/companion/pair',
            'expires_in' => 600,
            'interval' => 5,
        ], 201),
        'https://keystone.test/api/companion/pairings/poll' => Http::response([
            'status' => 'approved',
            'token' => 'kc_interactive_no_token_1234',
            'device' => ['id' => 42, 'name' => 'jeyker-thinkpad'],
        ], 200),
    ]);

    $runner = new class implements ProcessRunner
    {
        /** @var list<list<string>> */
        public array $commands = [];

        public function run(array $command): ProcessResultData
        {
            $this->commands[] = $command;

            return new ProcessResultData(0);
        }
    };

    $this->app->instance(Terminal::class, new class implements Terminal
    {
        public function isInteractiveTty(InputInterface $input): bool
        {
            return true;
        }
    });
    $this->app->instance(ServiceManager::class, new SystemdUserServiceManager($runner));

    $this->artisan('pair', ['--server' => 'https://keystone.test'])
        ->expectsConfirmation('Start Keystone Companion automatically when you log in?', 'no')
        ->expectsOutputToContain('service install')
        ->assertExitCode(0);

    expect(is_file($this->tempXdg.'/systemd/user/keystone-companion.service'))->toBeFalse()
        ->and($runner->commands)->toBe([]);
});

it('skips the service prompt when --no-service is passed even on an interactive TTY', function (): void {
    Http::fake([
        'https://keystone.test/api/companion/pairings' => Http::response([
            'user_code' => 'KQ7MX4PD',
            'device_code' => 'secret-device-code-abc',
            'verification_url' => 'https://keystone.test/companion/pair',
            'expires_in' => 600,
            'interval' => 5,
        ], 201),
        'https://keystone.test/api/companion/pairings/poll' => Http::response([
            'status' => 'approved',
            'token' => 'kc_no_service_flag_token_1234',
            'device' => ['id' => 42, 'name' => 'jeyker-thinkpad'],
        ], 200),
    ]);

    $this->app->instance(Terminal::class, new class implements Terminal
    {
        public function isInteractiveTty(InputInterface $input): bool
        {
            return true;
        }
    });

    $this->artisan('pair', ['--server' => 'https://keystone.test', '--no-service' => true])
        ->expectsOutputToContain('service install')
        ->assertExitCode(0);

    expect(is_file($this->tempXdg.'/systemd/user/keystone-companion.service'))->toBeFalse();
});

it('prints service install hint in non-interactive mode without prompting', function (): void {
    Http::fake([
        'https://keystone.test/api/companion/pairings' => Http::response([
            'user_code' => 'KQ7MX4PD',
            'device_code' => 'secret-device-code-abc',
            'verification_url' => 'https://keystone.test/companion/pair',
            'expires_in' => 600,
            'interval' => 5,
        ], 201),
        'https://keystone.test/api/companion/pairings/poll' => Http::response([
            'status' => 'approved',
            'token' => 'kc_non_interactive_token_1234',
            'device' => ['id' => 42, 'name' => 'jeyker-thinkpad'],
        ], 200),
    ]);

    $this->artisan('pair', ['--server' => 'https://keystone.test'])
        ->expectsOutputToContain('service install')
        ->assertExitCode(0);

    expect(is_file($this->tempXdg.'/systemd/user/keystone-companion.service'))->toBeFalse();
});

it('skips the service prompt on unsupported OS even on an interactive TTY', function (): void {
    Http::fake([
        'https://keystone.test/api/companion/pairings' => Http::response([
            'user_code' => 'KQ7MX4PD',
            'device_code' => 'secret-device-code-abc',
            'verification_url' => 'https://keystone.test/companion/pair',
            'expires_in' => 600,
            'interval' => 5,
        ], 201),
        'https://keystone.test/api/companion/pairings/poll' => Http::response([
            'status' => 'approved',
            'token' => 'kc_unsupported_os_token_1234',
            'device' => ['id' => 42, 'name' => 'jeyker-thinkpad'],
        ], 200),
    ]);

    $this->app->instance(Terminal::class, new class implements Terminal
    {
        public function isInteractiveTty(InputInterface $input): bool
        {
            return true;
        }
    });
    $this->app->instance(ServiceManager::class, new UnsupportedServiceManager);

    $this->artisan('pair', ['--server' => 'https://keystone.test'])
        ->expectsOutputToContain('keystone-companion run')
        ->assertExitCode(0);
});

it('warns without failing pairing if interactive service install fails', function (): void {
    Http::fake([
        'https://keystone.test/api/companion/pairings' => Http::response([
            'user_code' => 'KQ7MX4PD',
            'device_code' => 'secret-device-code-abc',
            'verification_url' => 'https://keystone.test/companion/pair',
            'expires_in' => 600,
            'interval' => 5,
        ], 201),
        'https://keystone.test/api/companion/pairings/poll' => Http::response([
            'status' => 'approved',
            'token' => 'kc_service_fail_token_1234',
            'device' => ['id' => 42, 'name' => 'jeyker-thinkpad'],
        ], 200),
    ]);

    $runner = new class implements ProcessRunner
    {
        public function run(array $command): ProcessResultData
        {
            return new ProcessResultData(1, '', 'Failed to connect to bus');
        }
    };

    $this->app->instance(Terminal::class, new class implements Terminal
    {
        public function isInteractiveTty(InputInterface $input): bool
        {
            return true;
        }
    });
    $this->app->instance(ServiceManager::class, new SystemdUserServiceManager($runner));

    $this->artisan('pair', ['--server' => 'https://keystone.test'])
        ->expectsConfirmation('Start Keystone Companion automatically when you log in?', 'yes')
        ->expectsOutputToContain('Failed to connect to bus')
        ->expectsOutputToContain('keystone-companion run')
        ->assertExitCode(0);

    expect(is_file($this->tempXdg.'/systemd/user/keystone-companion.service'))->toBeFalse();
});
