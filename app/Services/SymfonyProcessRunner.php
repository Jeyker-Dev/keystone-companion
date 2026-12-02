<?php

namespace App\Services;

use App\Contracts\ProcessRunner;
use App\Data\ProcessResultData;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

class SymfonyProcessRunner implements ProcessRunner
{
    public const float TIMEOUT_SECONDS = 15.0;

    /**
     * @param  list<string>  $command
     */
    public function run(array $command): ProcessResultData
    {
        $process = new Process($command);
        $process->setTimeout(self::TIMEOUT_SECONDS);

        try {
            $process->run();
        } catch (ExceptionInterface $exception) {
            return new ProcessResultData(
                exitCode: 1,
                output: $process->getOutput(),
                errorOutput: $exception->getMessage(),
            );
        }

        return new ProcessResultData(
            exitCode: $process->getExitCode() ?? 1,
            output: $process->getOutput(),
            errorOutput: $process->getErrorOutput(),
        );
    }
}
