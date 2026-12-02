<?php

namespace App\Services\Service;

use App\Contracts\ProcessRunner;
use App\Contracts\ServiceManager;
use App\Data\ServiceDefinitionData;
use App\Data\ServiceStatusData;
use App\Exceptions\ServiceManagerCommandException;

class LaunchdServiceManager implements ServiceManager
{
    public const string LABEL = 'dev.keystone.companion';

    public const string PLIST_FILENAME = self::LABEL.'.plist';

    public function __construct(
        private readonly ProcessRunner $processRunner,
        private readonly ?string $homeDirOverride = null,
        private readonly ?int $uidOverride = null,
    ) {}

    public function isSupported(): bool
    {
        return true;
    }

    public function unitPath(): string
    {
        return PosixServiceFiles::homeDir($this->homeDirOverride).'/Library/LaunchAgents/'.self::PLIST_FILENAME;
    }

    public function isInstalled(): bool
    {
        return is_file($this->unitPath());
    }

    public function install(ServiceDefinitionData $definition): void
    {
        $plistPath = $this->unitPath();
        $previousContents = PosixServiceFiles::readExisting($plistPath);

        $logDir = $this->logDirectory();
        PosixServiceFiles::ensureDirectory($logDir);

        $domain = $this->guiDomain();

        if ($this->isLoaded()) {
            $bootout = $this->processRunner->run(['launchctl', 'bootout', $domain, $plistPath]);

            if (! $bootout->isSuccessful()) {
                throw ServiceManagerCommandException::launchctl('bootout', $bootout->failureMessage());
            }
        }

        $plist = self::renderPlist(
            $definition,
            $logDir.'/companion.out.log',
            $logDir.'/companion.err.log',
        );

        PosixServiceFiles::write($plistPath, $plist);

        $bootstrap = $this->processRunner->run(['launchctl', 'bootstrap', $domain, $plistPath]);

        if (! $bootstrap->isSuccessful()) {
            PosixServiceFiles::restoreOrRemove($plistPath, $previousContents);

            throw ServiceManagerCommandException::launchctl('bootstrap', $bootstrap->failureMessage());
        }
    }

    public function status(): ServiceStatusData
    {
        $plistPath = $this->unitPath();

        if (! is_file($plistPath)) {
            return new ServiceStatusData(
                supported: true,
                installed: false,
                running: false,
                path: $plistPath,
            );
        }

        $result = $this->processRunner->run(['launchctl', 'print', $this->serviceTarget()]);

        if (! $result->isSuccessful()) {
            return new ServiceStatusData(
                supported: true,
                installed: true,
                running: false,
                path: $plistPath,
                state: 'not loaded',
                error: trim($result->errorOutput) !== '' ? trim($result->errorOutput) : null,
            );
        }

        $state = 'running';

        if (preg_match('/^\s*state\s*=\s*(\S+)/m', $result->output, $matches) === 1) {
            $state = $matches[1];
        }

        return new ServiceStatusData(
            supported: true,
            installed: true,
            running: $state === 'running',
            path: $plistPath,
            state: $state,
        );
    }

    public function uninstall(): void
    {
        $plistPath = $this->unitPath();

        if (! is_file($plistPath)) {
            return;
        }

        if ($this->isLoaded()) {
            $bootout = $this->processRunner->run(['launchctl', 'bootout', $this->guiDomain(), $plistPath]);

            if (! $bootout->isSuccessful()) {
                throw ServiceManagerCommandException::launchctl('bootout', $bootout->failureMessage());
            }
        }

        PosixServiceFiles::remove($plistPath);
    }

    public function logsHint(): string
    {
        return $this->logDirectory().'/';
    }

    public static function renderPlist(
        ServiceDefinitionData $definition,
        string $stdoutLogPath,
        string $stderrLogPath,
    ): string {
        $xmlEscape = static fn (string $value): string => htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $envLines = [
            '        <key>PATH</key>',
            '        <string>'.$xmlEscape($definition->pathEnv).'</string>',
        ];

        if ($definition->configDirEnv !== null && $definition->configDirEnv !== '') {
            $envLines[] = '        <key>KEYSTONE_COMPANION_CONFIG_DIR</key>';
            $envLines[] = '        <string>'.$xmlEscape($definition->configDirEnv).'</string>';
        }

        $envBlock = implode("\n", $envLines);

        return implode("\n", [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">',
            '<plist version="1.0">',
            '<dict>',
            '    <key>Label</key>',
            '    <string>'.$xmlEscape(self::LABEL).'</string>',
            '    <key>ProgramArguments</key>',
            '    <array>',
            '        <string>'.$xmlEscape($definition->phpBinary).'</string>',
            '        <string>'.$xmlEscape($definition->scriptPath).'</string>',
            '        <string>run</string>',
            '    </array>',
            '    <key>RunAtLoad</key>',
            '    <true/>',
            '    <key>KeepAlive</key>',
            '    <true/>',
            '    <key>EnvironmentVariables</key>',
            '    <dict>',
            $envBlock,
            '    </dict>',
            '    <key>StandardOutPath</key>',
            '    <string>'.$xmlEscape($stdoutLogPath).'</string>',
            '    <key>StandardErrorPath</key>',
            '    <string>'.$xmlEscape($stderrLogPath).'</string>',
            '</dict>',
            '</plist>',
            '',
        ]);
    }

    private function logDirectory(): string
    {
        return PosixServiceFiles::homeDir($this->homeDirOverride).'/Library/Logs/keystone-companion';
    }

    private function guiDomain(): string
    {
        return 'gui/'.$this->resolveUid();
    }

    private function serviceTarget(): string
    {
        return $this->guiDomain().'/'.self::LABEL;
    }

    private function resolveUid(): int
    {
        if ($this->uidOverride !== null) {
            return $this->uidOverride;
        }

        if (function_exists('posix_geteuid')) {
            return posix_geteuid();
        }

        $uid = getmyuid();

        return is_int($uid) ? $uid : 0;
    }

    private function isLoaded(): bool
    {
        return $this->processRunner
            ->run(['launchctl', 'print', $this->serviceTarget()])
            ->isSuccessful();
    }
}
