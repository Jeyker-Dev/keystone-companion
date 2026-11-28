<?php

namespace App\Services;

use App\Contracts\Sleeper;

class SystemSleeper implements Sleeper
{
    public function sleep(int $seconds, ?callable $shouldStop = null): void
    {
        $remaining = max(0, $seconds);

        for ($elapsed = 0; $elapsed < $remaining; $elapsed++) {
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }

            if ($shouldStop !== null && $shouldStop()) {
                return;
            }

            sleep(1);
        }
    }
}
