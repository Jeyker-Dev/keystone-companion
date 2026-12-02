<?php

use App\Contracts\ProcessRunner;
use App\Contracts\ServiceManager;
use App\Data\CompanionConfigData;
use App\Data\ProcessResultData;
use App\Services\AgentDetector;
use App\Services\ConfigStore;
use App\Services\Service\LaunchdServiceManager;
use App\Services\Service\SystemdUserServiceManager;
use App\Services\Service\UnsupportedServiceManager;

function makeFakeProcessRunner(?callable $responder = null): ProcessRunner
{
    return new class($responder) implements ProcessRunner
    {
        /** @var list<list<string>> */
        public array $commands = [];

        /** @var callable|null */
        private $responder;

        public function __construct(?callable $responder)
        {
            $this->responder = $responder;
        }

        public function run(array $command): ProcessResultData
        {
            $this->commands[] = $command;

            if ($this->responder !== null) {
                return ($this->responder)($command);
            }

            return new ProcessResultData(0);
        }
    };
}

beforeEach(function (): void {
    $this->tempHome = createTempTestDir('keystone-companion-svc-home');
    $this->tempXdg = $this->tempHome.'/xdg-config';
    $this->configDir = createTempTestDir('keystone-companion-svc-cfg');
    $this->fakeBinDir = createTempTestDir('keystone-companion-svc-bins');

    $this->originalHome = getenv('HOME');
    $this->originalXdg = getenv('XDG_CONFIG_HOME');

    putenv('HOME='.$this->tempHome);
    putenv('XDG_CONFIG_HOME='.$this->tempXdg);

    $this->app->instance(ConfigStore::class, new ConfigStore($this->configDir));
    $this->app->instance(AgentDetector::class, new AgentDetector($this->fakeBinDir));
});

afterEach(function (): void {
    if ($this->originalHome === false) {
        putenv('HOME');
    } else {
        putenv('HOME='.$this->originalHome);
    }

    if ($this->originalXdg === false) {
        putenv('XDG_CONFIG_HOME');
    } else {
        putenv('XDG_CONFIG_HOME='.$this->originalXdg);
    }

    removeTempTestDir($this->tempHome ?? null);
    removeTempTestDir($this->configDir ?? null);
    removeTempTestDir($this->fakeBinDir ?? null);
});

it('installs, reports status, restarts on idempotent reinstall, and uninstalls systemd user service', function (): void {
    app(ConfigStore::class)->save(new CompanionConfigData('https://keystone.test', 'kc_test_token_12345'));

    $active = false;
    $runner = makeFakeProcessRunner(function (array $command) use (&$active): ProcessResultData {
        if ($command === ['systemctl', '--user', 'enable', '--now', 'keystone-companion.service']) {
            $active = true;
        }

        if ($command === ['systemctl', '--user', 'disable', '--now', 'keystone-companion.service']) {
            $active = false;
        }

        if ($command === ['systemctl', '--user', 'is-active', 'keystone-companion.service']) {
            return $active
                ? new ProcessResultData(0, "active\n")
                : new ProcessResultData(3, "inactive\n");
        }

        return new ProcessResultData(0);
    });

    $this->app->instance(ServiceManager::class, new SystemdUserServiceManager($runner));

    $unitPath = $this->tempXdg.'/systemd/user/keystone-companion.service';

    // Fresh install
    $this->artisan('service install')
        ->expectsOutputToContain($unitPath)
        ->assertExitCode(0);

    expect(is_file($unitPath))->toBeTrue();
    expect(file_get_contents($unitPath))
        ->toContain('ExecStart='.PHP_BINARY.' '.realpath(base_path('keystone-companion')).' run')
        ->toContain('Restart=on-failure')
        ->toContain('RestartSec=10');

    expect($runner->commands)->toBe([
        ['systemctl', '--user', 'daemon-reload'],
        ['systemctl', '--user', 'enable', '--now', 'keystone-companion.service'],
    ]);

    // Status when running
    $this->artisan('service status')
        ->expectsOutputToContain($unitPath)
        ->expectsOutputToContain('Yes')
        ->assertExitCode(0);

    // Idempotent reinstall restarts the service
    $runner->commands = [];
    $this->artisan('service install')
        ->assertExitCode(0);

    expect($runner->commands)->toBe([
        ['systemctl', '--user', 'daemon-reload'],
        ['systemctl', '--user', 'enable', '--now', 'keystone-companion.service'],
        ['systemctl', '--user', 'restart', 'keystone-companion.service'],
    ]);

    // Uninstall
    $runner->commands = [];
    $this->artisan('service uninstall')
        ->assertExitCode(0);

    expect(is_file($unitPath))->toBeFalse();
    expect($runner->commands)->toBe([
        ['systemctl', '--user', 'disable', '--now', 'keystone-companion.service'],
        ['systemctl', '--user', 'daemon-reload'],
    ]);

    // Idempotent uninstall
    $runner->commands = [];
    $this->artisan('service uninstall')
        ->expectsOutputToContain('Service is not installed.')
        ->assertExitCode(0);

    expect($runner->commands)->toBe([]);

    // Status when not installed exits non-zero
    $this->artisan('service status')
        ->expectsOutputToContain($unitPath)
        ->expectsOutputToContain('No')
        ->assertExitCode(1);
});

it('falls back to ~/.config/systemd/user when XDG_CONFIG_HOME is unset', function (): void {
    putenv('XDG_CONFIG_HOME');
    app(ConfigStore::class)->save(new CompanionConfigData('https://keystone.test', 'kc_test_token_12345'));

    $runner = makeFakeProcessRunner();
    $this->app->instance(ServiceManager::class, new SystemdUserServiceManager($runner));

    $expectedPath = $this->tempHome.'/.config/systemd/user/keystone-companion.service';

    $this->artisan('service install')->assertExitCode(0);

    expect(is_file($expectedPath))->toBeTrue();
});

it('refuses service install when device is not paired', function (): void {
    $runner = makeFakeProcessRunner();
    $this->app->instance(ServiceManager::class, new SystemdUserServiceManager($runner));

    $this->artisan('service install')
        ->expectsOutputToContain('Run `keystone-companion pair` first.')
        ->assertExitCode(1);

    expect($runner->commands)->toBe([])
        ->and(is_file($this->tempXdg.'/systemd/user/keystone-companion.service'))->toBeFalse();
});

it('cleans up written unit file and exits non-zero when user systemd is unavailable', function (): void {
    app(ConfigStore::class)->save(new CompanionConfigData('https://keystone.test', 'kc_test_token_12345'));

    $runner = makeFakeProcessRunner(function (array $command): ProcessResultData {
        if ($command === ['systemctl', '--user', 'daemon-reload']) {
            return new ProcessResultData(1, '', 'Failed to connect to bus: No medium found');
        }

        return new ProcessResultData(0);
    });

    $this->app->instance(ServiceManager::class, new SystemdUserServiceManager($runner));

    $unitPath = $this->tempXdg.'/systemd/user/keystone-companion.service';

    $this->artisan('service install')
        ->expectsOutputToContain('Failed to connect to bus')
        ->assertExitCode(1);

    expect(is_file($unitPath))->toBeFalse();
});

it('exits non-zero when systemd service is installed but inactive', function (): void {
    $unitDir = $this->tempXdg.'/systemd/user';
    mkdir($unitDir, 0755, true);
    $unitPath = $unitDir.'/keystone-companion.service';
    file_put_contents($unitPath, '[Unit]');

    $runner = makeFakeProcessRunner(fn (): ProcessResultData => new ProcessResultData(3, "inactive\n"));
    $this->app->instance(ServiceManager::class, new SystemdUserServiceManager($runner));

    $this->artisan('service status')
        ->expectsOutputToContain($unitPath)
        ->expectsOutputToContain('No')
        ->assertExitCode(1);
});

it('installs, checks status, re-bootstraps after bootout, and uninstalls macOS launchd agent', function (): void {
    app(ConfigStore::class)->save(new CompanionConfigData('https://keystone.test', 'kc_test_token_12345'));

    $loaded = false;
    $runner = makeFakeProcessRunner(function (array $command) use (&$loaded): ProcessResultData {
        if ($command === ['launchctl', 'print', 'gui/501/dev.keystone.companion']) {
            return $loaded
                ? new ProcessResultData(0, "gui/501/dev.keystone.companion = {\n\tstate = running\n}\n")
                : new ProcessResultData(113, '', 'Could not find service');
        }

        if ($command[0] === 'launchctl' && $command[1] === 'bootstrap') {
            $loaded = true;
        }

        if ($command[0] === 'launchctl' && $command[1] === 'bootout') {
            $loaded = false;
        }

        return new ProcessResultData(0);
    });

    $this->app->instance(ServiceManager::class, new LaunchdServiceManager($runner, $this->tempHome, 501));

    $plistPath = $this->tempHome.'/Library/LaunchAgents/dev.keystone.companion.plist';

    // Fresh install
    $this->artisan('service install')
        ->expectsOutputToContain($plistPath)
        ->assertExitCode(0);

    expect(is_file($plistPath))->toBeTrue()
        ->and(is_dir($this->tempHome.'/Library/Logs/keystone-companion'))->toBeTrue();

    expect($runner->commands)->toBe([
        ['launchctl', 'print', 'gui/501/dev.keystone.companion'],
        ['launchctl', 'bootstrap', 'gui/501', $plistPath],
    ]);

    // Status when running
    $this->artisan('service status')
        ->expectsOutputToContain($plistPath)
        ->expectsOutputToContain('Yes')
        ->assertExitCode(0);

    // Reinstall boots out first then bootstraps
    $runner->commands = [];
    $this->artisan('service install')
        ->assertExitCode(0);

    expect($runner->commands)->toBe([
        ['launchctl', 'print', 'gui/501/dev.keystone.companion'],
        ['launchctl', 'bootout', 'gui/501', $plistPath],
        ['launchctl', 'bootstrap', 'gui/501', $plistPath],
    ]);

    // Uninstall
    $runner->commands = [];
    $this->artisan('service uninstall')
        ->assertExitCode(0);

    expect(is_file($plistPath))->toBeFalse();
    expect($runner->commands)->toBe([
        ['launchctl', 'print', 'gui/501/dev.keystone.companion'],
        ['launchctl', 'bootout', 'gui/501', $plistPath],
    ]);

    // Idempotent uninstall
    $runner->commands = [];
    $this->artisan('service uninstall')
        ->expectsOutputToContain('Service is not installed.')
        ->assertExitCode(0);

    expect($runner->commands)->toBe([]);
});

it('refuses service commands on unsupported operating systems without writing files', function (string $action): void {
    app(ConfigStore::class)->save(new CompanionConfigData('https://keystone.test', 'kc_test_token_12345'));
    $this->app->instance(ServiceManager::class, new UnsupportedServiceManager);

    $this->artisan("service {$action}")
        ->expectsOutputToContain('Running as a service is supported on Linux (systemd) and macOS for now. Keep `keystone-companion run` open instead.')
        ->assertExitCode(1);
})->with(['install', 'status', 'uninstall']);

it('rejects unknown service actions', function (): void {
    $this->artisan('service bogus')
        ->assertExitCode(1);
});

it('displays help when service command is invoked without an action', function (): void {
    $this->artisan('service')
        ->expectsOutputToContain('keystone-companion service <action>')
        ->expectsOutputToContain('uninstall')
        ->assertExitCode(0);
});

it('displays Service line in top-level status command', function (): void {
    $unitDir = $this->tempXdg.'/systemd/user';
    $unitPath = $unitDir.'/keystone-companion.service';

    $running = false;
    $runner = makeFakeProcessRunner(function () use (&$running): ProcessResultData {
        return $running
            ? new ProcessResultData(0, "active\n")
            : new ProcessResultData(3, "inactive\n");
    });

    $this->app->instance(ServiceManager::class, new SystemdUserServiceManager($runner));

    // Not installed
    $this->artisan('status')
        ->expectsOutputToContain('Service: Not installed')
        ->assertExitCode(0);

    // Installed, not running
    mkdir($unitDir, 0755, true);
    file_put_contents($unitPath, '[Unit]');

    $this->artisan('status')
        ->expectsOutputToContain('Service: Installed (not running)')
        ->assertExitCode(0);

    // Installed and running
    $running = true;

    $this->artisan('status')
        ->expectsOutputToContain('Service: Installed (running)')
        ->assertExitCode(0);
});
