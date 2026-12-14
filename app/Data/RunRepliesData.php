<?php

namespace App\Data;

readonly class RunRepliesData
{
    /**
     * @param  list<RunReplyData>  $replies
     */
    public function __construct(
        public bool $cancelRequested,
        public array $replies,
    ) {}
}
