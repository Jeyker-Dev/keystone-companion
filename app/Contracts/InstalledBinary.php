<?php

namespace App\Contracts;

interface InstalledBinary
{
    public function path(): ?string;
}
