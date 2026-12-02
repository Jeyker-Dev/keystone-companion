<?php

namespace App\Contracts;

use Symfony\Component\Console\Input\InputInterface;

interface Terminal
{
    public function isInteractiveTty(InputInterface $input): bool;
}
