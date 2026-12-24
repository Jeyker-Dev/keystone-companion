<?php

namespace App\Contracts;

use App\Data\ReleaseData;

interface ReleaseSource
{
    public function latest(): ReleaseData;
}
