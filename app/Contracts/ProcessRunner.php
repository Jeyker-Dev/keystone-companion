<?php

namespace App\Contracts;

use App\Data\ProcessResultData;

interface ProcessRunner
{
    /**
     * @param  list<string>  $command
     */
    public function run(array $command): ProcessResultData;
}
