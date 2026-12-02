<?php

namespace App\Data;

readonly class ProcessResultData
{
    public function __construct(
        public int $exitCode,
        public string $output = '',
        public string $errorOutput = '',
    ) {}

    public function isSuccessful(): bool
    {
        return $this->exitCode === 0;
    }

    public function failureMessage(): string
    {
        $error = trim($this->errorOutput);

        if ($error !== '') {
            return $error;
        }

        $output = trim($this->output);

        if ($output !== '') {
            return $output;
        }

        return "exit code {$this->exitCode}";
    }
}
