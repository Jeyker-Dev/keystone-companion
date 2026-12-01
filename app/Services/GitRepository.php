<?php

namespace App\Services;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class GitRepository
{
    public const float GIT_TIMEOUT_SECONDS = 15.0;

    public function isWorkTree(string $path): bool
    {
        if (! is_dir($path)) {
            return false;
        }

        $process = new Process(['git', '-C', $path, 'rev-parse', '--is-inside-work-tree']);
        $process->setTimeout(self::GIT_TIMEOUT_SECONDS);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return false;
        }

        return $process->isSuccessful() && trim($process->getOutput()) === 'true';
    }
}
