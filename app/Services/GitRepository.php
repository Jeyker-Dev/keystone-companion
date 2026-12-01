<?php

namespace App\Services;

use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class GitRepository
{
    public const float GIT_TIMEOUT_SECONDS = 15.0;

    public const int MAX_DIFF_BYTES = 262144;

    public function isWorkTree(string $path): bool
    {
        if (! is_dir($path)) {
            return false;
        }

        $process = $this->run(['git', '-C', $path, 'rev-parse', '--is-inside-work-tree']);

        return $process->isSuccessful() && trim($process->getOutput()) === 'true';
    }

    public function headCommit(string $repoPath): string
    {
        $process = $this->runOrFail(
            ['git', '-C', $repoPath, 'rev-parse', 'HEAD'],
            "resolve HEAD commit in [{$repoPath}]",
        );

        return trim($process->getOutput());
    }

    public function createWorktree(string $repoPath, string $branchName, string $worktreeDir): void
    {
        $parentDir = dirname($worktreeDir);

        if (! is_dir($parentDir) && ! mkdir($parentDir, 0700, true) && ! is_dir($parentDir)) {
            throw new RuntimeException("Unable to create worktree parent directory [{$parentDir}].");
        }

        $this->runOrFail(
            ['git', '-C', $repoPath, 'worktree', 'add', '-b', $branchName, $worktreeDir, 'HEAD'],
            "create worktree [{$worktreeDir}] on branch [{$branchName}]",
        );
    }

    public function commitAllIfChanged(string $worktreeDir, string $message): bool
    {
        $this->runOrFail(
            ['git', '-C', $worktreeDir, 'add', '-A'],
            "stage changes in [{$worktreeDir}]",
        );

        $status = $this->runOrFail(
            ['git', '-C', $worktreeDir, 'status', '--porcelain'],
            "check git status in [{$worktreeDir}]",
        );

        if (trim($status->getOutput()) === '') {
            return false;
        }

        $this->runOrFail(
            ['git', '-C', $worktreeDir, 'commit', '-m', $message],
            "commit agent run changes in [{$worktreeDir}]",
        );

        return true;
    }

    /**
     * @return array{files: int, insertions: int, deletions: int}
     */
    public function diffStat(string $worktreeDir, string $baseCommit): array
    {
        $process = $this->runOrFail(
            ['git', '-C', $worktreeDir, 'diff', '--numstat', "{$baseCommit}..HEAD"],
            "compute diff stat in [{$worktreeDir}]",
        );

        $files = 0;
        $insertions = 0;
        $deletions = 0;

        $lines = preg_split('/\R/', trim($process->getOutput())) ?: [];

        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }

            $parts = explode("\t", $line);

            if (count($parts) < 3) {
                continue;
            }

            $files++;

            if (is_numeric($parts[0])) {
                $insertions += (int) $parts[0];
            }

            if (is_numeric($parts[1])) {
                $deletions += (int) $parts[1];
            }
        }

        return [
            'files' => $files,
            'insertions' => $insertions,
            'deletions' => $deletions,
        ];
    }

    public function unifiedDiff(string $worktreeDir, string $baseCommit): string
    {
        $process = $this->runOrFail(
            ['git', '-C', $worktreeDir, 'diff', "{$baseCommit}..HEAD"],
            "compute unified diff in [{$worktreeDir}]",
        );

        $diff = $process->getOutput();

        if (strlen($diff) <= self::MAX_DIFF_BYTES) {
            return $diff;
        }

        return mb_strcut($diff, 0, self::MAX_DIFF_BYTES, 'UTF-8');
    }

    /**
     * @param  list<string>  $command
     */
    private function run(array $command): Process
    {
        $process = new Process($command);
        $process->setTimeout(self::GIT_TIMEOUT_SECONDS);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return $process;
        }

        return $process;
    }

    /**
     * @param  list<string>  $command
     */
    private function runOrFail(array $command, string $action): Process
    {
        $process = $this->run($command);

        if (! $process->isSuccessful()) {
            $error = trim($process->getErrorOutput()) ?: trim($process->getOutput()) ?: 'unknown git error';
            throw new RuntimeException("Failed to {$action}: {$error}");
        }

        return $process;
    }
}
