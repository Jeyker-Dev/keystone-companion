<?php

namespace App\Services;

use App\Contracts\Terminal;
use Symfony\Component\Console\Input\InputInterface;

class SystemTerminal implements Terminal
{
    public function isInteractiveTty(InputInterface $input): bool
    {
        return $input->isInteractive()
            && function_exists('stream_isatty')
            && @stream_isatty(STDIN);
    }
}
