<?php

namespace App\Services;

use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class WorktreeSetupRunner
{
    public const float DEFAULT_TIMEOUT_SECONDS = 600.0;

    public const int MAX_LOG_OUTPUT_CHARS = 2000;

    private const int STREAM_TAIL_BUFFER_CHARS = 8192;

    /**
     * Environment variables forwarded from the companion process when set.
     *
     * @var list<string>
     */
    public const array ENV_ALLOWLIST = [
        'PATH',
        'HOME',
        'LANG',
        'COMPOSER_HOME',
        'COMPOSER_CACHE_DIR',
        'PNPM_HOME',
        'NPM_CONFIG_CACHE',
    ];

    public function __construct(
        private readonly ConfigStore $configStore,
        private readonly float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
    ) {}

    /**
     * Run a configured setup command list inside the run's worktree with an allowlisted environment.
     *
     * @param  list<string>  $command
     */
    public function run(array $command, string $worktreeDir, int $runId): void
    {
        $validated = SetupCommandValidator::validate($command);
        $env = $this->buildAllowlistedEnv();
        $pathEnv = is_string($env['PATH'] ?? null) ? $env['PATH'] : '';
        $executable = $this->resolveProgramInPath($validated[0], $pathEnv);

        if ($executable === null) {
            throw new RuntimeException('Setup command program not found.');
        }

        $process = new Process([$executable, ...array_slice($validated, 1)], $worktreeDir, $env);
        $process->setTimeout($this->timeoutSeconds);

        $outputTail = '';
        $appendOutput = static function (string $type, string $buffer) use (&$outputTail): void {
            $outputTail .= $buffer;

            if (mb_strlen($outputTail, 'UTF-8') > self::STREAM_TAIL_BUFFER_CHARS) {
                $outputTail = mb_substr($outputTail, -self::STREAM_TAIL_BUFFER_CHARS, null, 'UTF-8');
            }
        };

        try {
            $process->run($appendOutput);
        } catch (ProcessTimedOutException) {
            $process->stop(0);
            $this->writeRunLog($runId, $outputTail);

            throw new RuntimeException('Setup command timed out.');
        }

        if (! $process->isSuccessful()) {
            $this->writeRunLog($runId, $outputTail);
            $exitCode = $process->getExitCode() ?? 1;

            throw new RuntimeException("Setup command failed with exit code {$exitCode}.");
        }
    }

    /**
     * Build the child environment map, explicitly clearing non-allowlisted variables.
     *
     * @return array<string, string|false>
     */
    private function buildAllowlistedEnv(): array
    {
        $env = [];

        foreach (array_keys(getenv() + $_ENV + $_SERVER) as $key) {
            if (is_string($key) && $key !== '') {
                $env[$key] = false;
            }
        }

        foreach (self::ENV_ALLOWLIST as $key) {
            $value = getenv($key);

            if (is_string($value) && $value !== '') {
                $env[$key] = $value;
            }
        }

        return $env;
    }

    private function resolveProgramInPath(string $program, string $pathEnv): ?string
    {
        if ($pathEnv === '') {
            return null;
        }

        $directories = array_filter(
            explode(PATH_SEPARATOR, $pathEnv),
            static fn (string $dir): bool => trim($dir) !== '',
        );

        $extensions = PHP_OS_FAMILY === 'Windows' ? ['', '.exe', '.cmd', '.bat'] : [''];

        foreach ($directories as $directory) {
            $trimmedDir = rtrim($directory, '\\/');

            foreach ($extensions as $extension) {
                $candidate = $trimmedDir.DIRECTORY_SEPARATOR.$program.$extension;

                if (is_file($candidate) && is_executable($candidate)) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    private function writeRunLog(int $runId, string $output): void
    {
        if ($output === '') {
            return;
        }

        $tail = mb_strlen($output, 'UTF-8') > self::MAX_LOG_OUTPUT_CHARS
            ? mb_substr($output, -self::MAX_LOG_OUTPUT_CHARS, null, 'UTF-8')
            : $output;

        $logsDir = $this->configStore->dataDirectory().DIRECTORY_SEPARATOR.'logs';

        if (! is_dir($logsDir) && ! mkdir($logsDir, 0700, true) && ! is_dir($logsDir)) {
            return;
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            @chmod($logsDir, 0700);
        }

        $logPath = $logsDir.DIRECTORY_SEPARATOR."run-{$runId}-setup.log";
        @file_put_contents($logPath, $tail);

        if (PHP_OS_FAMILY !== 'Windows' && is_file($logPath)) {
            @chmod($logPath, 0600);
        }
    }
}
