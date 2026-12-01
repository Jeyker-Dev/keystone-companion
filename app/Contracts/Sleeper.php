<?php

namespace App\Contracts;

interface Sleeper
{
    /**
     * Pause execution for the requested number of seconds, optionally aborting early if $shouldStop returns true.
     *
     * @param  (callable(): bool)|null  $shouldStop
     */
    public function sleep(int $seconds, ?callable $shouldStop = null): void;

    /**
     * Pause execution for the requested number of milliseconds, optionally aborting early if $shouldStop returns true.
     *
     * @param  (callable(): bool)|null  $shouldStop
     */
    public function sleepMilliseconds(int $milliseconds, ?callable $shouldStop = null): void;
}
