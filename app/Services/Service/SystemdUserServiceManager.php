<?php

namespace App\Services\Service;

use App\Contracts\ProcessRunner;
use App\Contracts\ServiceManager;
use App\Data\ServiceDefinitionData;
use App\Data\ServiceStatusData;
use App\Exceptions\ServiceManagerCommandException;

class SystemdUserServiceManager implements ServiceManager
{
    public const string UNIT_NAME = 'keystone-companion.service';

    public const string SERVICE_NAME = 'keystone-companion';

    public const int RESTART_DELAY_SECONDS = 10;

    public function __construct(
        private readonly ProcessRunner $processRunner,
        private readonly ?string $unitPathOverride = null,
    ) {}

    public function isSupported(): bool
    {
        return true;
    }

    public function unitPath(): string
    {
        if ($this->unitPathOverride !== null && trim($this->unitPathOverride) !== '') {
            return $this->unitPathOverride;
        }

        $xdgConfigHome = getenv('XDG_CONFIG_HOME');

        $baseConfigDir = is_string($xdgConfigHome) && trim($xdgConfigHome) !== ''
            ? rtrim(trim($xdgConfigHome), '/')
            : PosixServiceFiles::homeDir().'/.config';

        return $baseConfigDir.'/systemd/user/'.self::UNIT_NAME;
    }

    public function isInstalled(): bool
    {
        return is_file($this->unitPath());
    }

    public function install(ServiceDefinitionData $definition): void
    {
        $unitPath = $this->unitPath();
        $previousContents = PosixServiceFiles::readExisting($unitPath);
        $wasInstalled = $previousContents !== null;

        PosixServiceFiles::write($unitPath, self::renderUnit($definition));

        $this->runOrRollback(['systemctl', '--user', 'daemon-reload'], 'daemon-reload', $unitPath, $previousContents);
        $this->runOrRollback(['systemctl', '--user', 'enable', '--now', self::UNIT_NAME], 'enable --now', $unitPath, $previousContents);

        if ($wasInstalled) {
            $restart = $this->processRunner->run(['systemctl', '--user', 'restart', self::UNIT_NAME]);

            if (! $restart->isSuccessful()) {
                throw ServiceManagerCommandException::systemctl('restart', $restart->failureMessage());
            }
        }
    }

    public function status(): ServiceStatusData
    {
        $unitPath = $this->unitPath();

        if (! is_file($unitPath)) {
            return new ServiceStatusData(
                supported: true,
                installed: false,
                running: false,
                path: $unitPath,
            );
        }

        $result = $this->processRunner->run(['systemctl', '--user', 'is-active', self::UNIT_NAME]);
        $state = trim($result->output);
        $running = $result->isSuccessful() && $state === 'active';
        $error = (! $result->isSuccessful() && trim($result->errorOutput) !== '')
            ? trim($result->errorOutput)
            : null;

        return new ServiceStatusData(
            supported: true,
            installed: true,
            running: $running,
            path: $unitPath,
            state: $state !== '' ? $state : null,
            error: $error,
        );
    }

    public function uninstall(): void
    {
        $unitPath = $this->unitPath();

        if (! is_file($unitPath)) {
            return;
        }

        $disable = $this->processRunner->run(['systemctl', '--user', 'disable', '--now', self::UNIT_NAME]);

        if (! $disable->isSuccessful()) {
            throw ServiceManagerCommandException::systemctl('disable --now', $disable->failureMessage());
        }

        PosixServiceFiles::remove($unitPath);

        $reload = $this->processRunner->run(['systemctl', '--user', 'daemon-reload']);

        if (! $reload->isSuccessful()) {
            throw ServiceManagerCommandException::systemctl('daemon-reload', $reload->failureMessage());
        }
    }

    public function logsHint(): string
    {
        return 'journalctl --user -u '.self::SERVICE_NAME.' -f';
    }

    public static function renderUnit(ServiceDefinitionData $definition): string
    {
        $execStart = implode(' ', [
            self::formatExecArg($definition->phpBinary),
            self::formatExecArg($definition->scriptPath),
            'run',
        ]);

        $lines = [
            '[Unit]',
            'Description=Keystone Companion Daemon',
            'After=network-online.target',
            'Wants=network-online.target',
            '',
            '[Service]',
            'Type=simple',
            "ExecStart={$execStart}",
            'Restart=on-failure',
            'RestartSec='.self::RESTART_DELAY_SECONDS,
            self::formatEnv('PATH', $definition->pathEnv),
        ];

        if ($definition->configDirEnv !== null && $definition->configDirEnv !== '') {
            $lines[] = self::formatEnv('KEYSTONE_COMPANION_CONFIG_DIR', $definition->configDirEnv);
        }

        $lines = array_merge($lines, [
            '',
            '[Install]',
            'WantedBy=default.target',
            '',
        ]);

        return implode("\n", $lines);
    }

    /**
     * @param  list<string>  $command
     */
    private function runOrRollback(
        array $command,
        string $subcommand,
        string $unitPath,
        ?string $previousContents,
    ): void {
        $result = $this->processRunner->run($command);

        if ($result->isSuccessful()) {
            return;
        }

        PosixServiceFiles::restoreOrRemove($unitPath, $previousContents);

        throw ServiceManagerCommandException::systemctl($subcommand, $result->failureMessage());
    }

    private static function formatExecArg(string $argument): string
    {
        $escaped = str_replace('%', '%%', $argument);

        if (preg_match('/[\s"\'\\\\$]/', $escaped) === 1) {
            $escaped = str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $escaped);

            return '"'.$escaped.'"';
        }

        return $escaped;
    }

    private static function formatEnv(string $key, string $value): string
    {
        $escaped = str_replace('%', '%%', $value);

        if (preg_match('/[\s"\'\\\\$]/', $escaped) === 1) {
            $escaped = str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $escaped);

            return "Environment=\"{$key}={$escaped}\"";
        }

        return "Environment={$key}={$escaped}";
    }
}
