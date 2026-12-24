<?php

namespace App\Services\Update;

use App\Contracts\InstalledBinary;
use Phar;

class PharInstalledBinary implements InstalledBinary
{
    public function path(): ?string
    {
        $running = Phar::running(false);

        return $running === '' ? null : $running;
    }
}
