<?php

use App\Contracts\ProcessRunner;
use App\Data\CompanionConfigData;
use App\Data\ProcessResultData;
use App\Data\ServiceDefinitionData;
use App\Services\Service\LaunchdServiceManager;
use App\Services\Service\ServiceDefinitionResolver;
use App\Services\Service\ServiceManagerFactory;
use App\Services\Service\SystemdUserServiceManager;
use App\Services\Service\UnsupportedServiceManager;

beforeEach(function (): void {
    $this->tempRoot = createTempTestDir('keystone-companion-unit-svc');
    $this->originalPath = getenv('PATH');
    $this->originalConfigDir = getenv(CompanionConfigData::CONFIG_DIR_ENV_KEY);
});

afterEach(function (): void {
    if ($this->originalPath === false) {
        putenv('PATH');
    } else {
        putenv('PATH='.$this->originalPath);
    }

    if ($this->originalConfigDir === false) {
        putenv(CompanionConfigData::CONFIG_DIR_ENV_KEY);
    } else {
        putenv(CompanionConfigData::CONFIG_DIR_ENV_KEY.'='.$this->originalConfigDir);
    }

    removeTempTestDir($this->tempRoot ?? null);
});

it('resolves definition with PHAR realpath, PATH, and optional config dir', function (): void {
    $realPhar = $this->tempRoot.'/real-companion.phar';
    file_put_contents($realPhar, 'phar-stub');
    $symlinkPhar = $this->tempRoot.'/link-companion';
    symlink($realPhar, $symlinkPhar);

    putenv('PATH=/custom/bin:/usr/bin');
    putenv(CompanionConfigData::CONFIG_DIR_ENV_KEY.'=/custom/config/dir');

    $resolver = new ServiceDefinitionResolver;
    $definition = $resolver->resolve(
        pharPath: $symlinkPhar,
        entryScriptPath: '/ignored/in/phar/mode',
        phpBinary: '/usr/local/bin/php',
    );

    expect($definition->phpBinary)->toBe('/usr/local/bin/php')
        ->and($definition->scriptPath)->toBe(realpath($realPhar))
        ->and($definition->pathEnv)->toBe('/custom/bin:/usr/bin')
        ->and($definition->configDirEnv)->toBe('/custom/config/dir');
});

it('falls back to absolute entry script path in dev mode and omits unset config dir', function (): void {
    putenv('PATH=/usr/local/bin:/usr/bin');
    putenv(CompanionConfigData::CONFIG_DIR_ENV_KEY);

    $resolver = new ServiceDefinitionResolver;
    $definition = $resolver->resolve(
        pharPath: '',
        entryScriptPath: base_path('keystone-companion'),
        phpBinary: PHP_BINARY,
    );

    expect($definition->phpBinary)->toBe(PHP_BINARY)
        ->and($definition->scriptPath)->toBe(realpath(base_path('keystone-companion')))
        ->and($definition->pathEnv)->toBe('/usr/local/bin:/usr/bin')
        ->and($definition->configDirEnv)->toBeNull();
});

it('renders a valid systemd user unit with Restart=on-failure, RestartSec=10, PATH, and optional config dir', function (): void {
    $definition = new ServiceDefinitionData(
        phpBinary: '/usr/bin/php',
        scriptPath: '/home/jeyker/.local/bin/keystone-companion',
        pathEnv: '/home/jeyker/.local/bin:/usr/local/bin:/usr/bin',
        configDirEnv: '/tmp/my config dir/keystone',
    );

    $unit = SystemdUserServiceManager::renderUnit($definition);

    expect($unit)
        ->toContain('[Unit]')
        ->toContain('[Service]')
        ->toContain('ExecStart=/usr/bin/php /home/jeyker/.local/bin/keystone-companion run')
        ->toContain('Restart=on-failure')
        ->toContain('RestartSec=10')
        ->toContain('Environment=PATH=/home/jeyker/.local/bin:/usr/local/bin:/usr/bin')
        ->toContain('Environment="KEYSTONE_COMPANION_CONFIG_DIR=/tmp/my config dir/keystone"')
        ->toContain('[Install]')
        ->toContain('WantedBy=default.target');
});

it('omits KEYSTONE_COMPANION_CONFIG_DIR from systemd unit when not set', function (): void {
    $definition = new ServiceDefinitionData(
        phpBinary: '/usr/bin/php',
        scriptPath: '/opt/keystone/keystone-companion',
        pathEnv: '/usr/bin:/bin',
        configDirEnv: null,
    );

    $unit = SystemdUserServiceManager::renderUnit($definition);

    expect($unit)
        ->toContain('Environment=PATH=/usr/bin:/bin')
        ->not->toContain('KEYSTONE_COMPANION_CONFIG_DIR');
});

it('renders a valid macOS launchd plist with RunAtLoad, KeepAlive, logs, PATH, and config dir', function (): void {
    $definition = new ServiceDefinitionData(
        phpBinary: '/opt/homebrew/bin/php',
        scriptPath: '/Users/jeyker/.local/bin/keystone-companion',
        pathEnv: '/opt/homebrew/bin:/usr/local/bin:/usr/bin',
        configDirEnv: '/Users/jeyker/custom & dir',
    );

    $plist = LaunchdServiceManager::renderPlist(
        $definition,
        '/Users/jeyker/Library/Logs/keystone-companion/companion.out.log',
        '/Users/jeyker/Library/Logs/keystone-companion/companion.err.log',
    );

    $dom = new DOMDocument;
    expect($dom->loadXML($plist))->toBeTrue();

    expect($plist)
        ->toContain('<key>Label</key>')
        ->toContain('<string>dev.keystone.companion</string>')
        ->toContain('<key>ProgramArguments</key>')
        ->toContain('<string>/opt/homebrew/bin/php</string>')
        ->toContain('<string>/Users/jeyker/.local/bin/keystone-companion</string>')
        ->toContain('<string>run</string>')
        ->toContain('<key>RunAtLoad</key>')
        ->toContain('<true/>')
        ->toContain('<key>KeepAlive</key>')
        ->toContain('<key>EnvironmentVariables</key>')
        ->toContain('<key>PATH</key>')
        ->toContain('<string>/opt/homebrew/bin:/usr/local/bin:/usr/bin</string>')
        ->toContain('<key>KEYSTONE_COMPANION_CONFIG_DIR</key>')
        ->toContain('<string>/Users/jeyker/custom &amp; dir</string>')
        ->toContain('<key>StandardOutPath</key>')
        ->toContain('<string>/Users/jeyker/Library/Logs/keystone-companion/companion.out.log</string>')
        ->toContain('<key>StandardErrorPath</key>')
        ->toContain('<string>/Users/jeyker/Library/Logs/keystone-companion/companion.err.log</string>');
});

it('selects the appropriate ServiceManager implementation by OS family', function (): void {
    $runner = new class implements ProcessRunner
    {
        public function run(array $command): ProcessResultData
        {
            return new ProcessResultData(0);
        }
    };

    expect(ServiceManagerFactory::forOsFamily('Linux', $runner))->toBeInstanceOf(SystemdUserServiceManager::class)
        ->and(ServiceManagerFactory::forOsFamily('Darwin', $runner))->toBeInstanceOf(LaunchdServiceManager::class)
        ->and(ServiceManagerFactory::forOsFamily('Windows', $runner))->toBeInstanceOf(UnsupportedServiceManager::class)
        ->and(ServiceManagerFactory::forOsFamily('BSD', $runner))->toBeInstanceOf(UnsupportedServiceManager::class);
});
