<?php

namespace App\Services;

use App\Data\DetectedAgentData;
use App\Enums\AgentCli;
use App\Enums\AgentKind;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class AgentDetector
{
    public const float PROCESS_TIMEOUT_SECONDS = 3.0;

    private const int MAX_VERSION_LENGTH = 60;

    public function __construct(
        private readonly ?string $pathOverride = null,
    ) {}

    /**
     * Detect installed agent CLIs from the fixed allowlist only.
     *
     * @return list<DetectedAgentData>
     */
    public function detect(): array
    {
        $searchPath = $this->resolveSearchPath();
        $detected = [];

        foreach (AgentCli::cases() as $cli) {
            $version = $this->detectCliVersion($cli, $searchPath);

            if ($version !== null) {
                $detected[] = new DetectedAgentData($cli, $version, capabilities: $this->askCapabilitiesFor($cli));
            }
        }

        return $detected;
    }

    /**
     * @return list<string>|null
     */
    private function askCapabilitiesFor(AgentCli $cli): ?array
    {
        foreach (AgentKind::cases() as $agentKind) {
            if ($agentKind->toAgentCli() === $cli && $this->findFirstExecutable($agentKind->acpBinaryNames()) !== null) {
                return ['ask'];
            }
        }

        return null;
    }

    public function findBinary(AgentCli $cli): ?string
    {
        return $this->findFirstExecutable($cli->candidateBinaries());
    }

    /**
     * @param  list<string>  $binaryNames
     */
    public function findFirstExecutable(array $binaryNames): ?string
    {
        $searchPath = $this->resolveSearchPath();

        foreach ($binaryNames as $binaryName) {
            $executablePath = $this->findExecutableInPath($binaryName, $searchPath);

            if ($executablePath !== null) {
                return $executablePath;
            }
        }

        return null;
    }

    private function detectCliVersion(AgentCli $cli, string $searchPath): ?string
    {
        foreach ($cli->candidateBinaries() as $binaryName) {
            $executablePath = $this->findExecutableInPath($binaryName, $searchPath);

            if ($executablePath === null) {
                continue;
            }

            $version = $this->readBinaryVersion($executablePath);

            if ($version !== null) {
                return $version;
            }
        }

        return null;
    }

    private function readBinaryVersion(string $executablePath): ?string
    {
        $process = new Process([$executablePath, '--version']);
        $process->setTimeout(self::PROCESS_TIMEOUT_SECONDS);

        try {
            $process->run();
        } catch (ProcessTimedOutException|ProcessFailedException) {
            return null;
        }

        if (! $process->isSuccessful()) {
            return null;
        }

        $output = trim($process->getOutput());

        if ($output === '') {
            $output = trim($process->getErrorOutput());
        }

        return $this->parseVersion($output);
    }

    private function parseVersion(string $output): ?string
    {
        if ($output === '') {
            return null;
        }

        if (preg_match('/(?:^|[^\d.])v?(\d+\.\d+(?:\.\d+)?(?:[-+][0-9A-Za-z.-]+)?)\b/i', $output, $matches) === 1) {
            return substr($matches[1], 0, self::MAX_VERSION_LENGTH);
        }

        $firstLine = trim(strtok($output, "\r\n") ?: '');

        if ($firstLine === '') {
            return null;
        }

        return substr($firstLine, 0, self::MAX_VERSION_LENGTH);
    }

    private function resolveSearchPath(): string
    {
        if ($this->pathOverride !== null) {
            return $this->pathOverride;
        }

        $envPath = getenv('PATH');

        return is_string($envPath) ? $envPath : '';
    }

    private function findExecutableInPath(string $binaryName, string $searchPath): ?string
    {
        if ($searchPath === '') {
            return null;
        }

        $directories = array_filter(
            explode(PATH_SEPARATOR, $searchPath),
            static fn (string $dir): bool => trim($dir) !== '',
        );

        $extensions = PHP_OS_FAMILY === 'Windows' ? ['', '.exe', '.cmd', '.bat'] : [''];

        foreach ($directories as $directory) {
            $trimmedDir = rtrim($directory, '\\/');

            foreach ($extensions as $extension) {
                $candidate = $trimmedDir.DIRECTORY_SEPARATOR.$binaryName.$extension;

                if (is_file($candidate) && is_executable($candidate)) {
                    return $candidate;
                }
            }
        }

        return null;
    }
}
