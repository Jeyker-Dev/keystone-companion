<?php

namespace App\Services\Acp;

use JsonException;
use RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

class AcpClient
{
    private const string JSON_RPC_VERSION = '2.0';

    private ?Process $process = null;

    private ?InputStream $inputStream = null;

    private string $stdoutBuffer = '';

    private int $nextRequestId = 1;

    /**
     * @param  list<string>  $arguments
     */
    public function start(string $binaryPath, array $arguments, string $workingDirectory): void
    {
        $this->stdoutBuffer = '';
        $this->nextRequestId = 1;
        $this->inputStream = new InputStream;

        $this->process = new Process([$binaryPath, ...$arguments], $workingDirectory);
        $this->process->setTimeout(null);
        $this->process->setInput($this->inputStream);
        $this->process->start();
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function sendRequest(string $method, array $params): int
    {
        $id = $this->nextRequestId++;

        $this->writeLine([
            'jsonrpc' => self::JSON_RPC_VERSION,
            'id' => $id,
            'method' => $method,
            'params' => $params,
        ]);

        return $id;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function sendNotification(string $method, array $params): void
    {
        $this->writeLine([
            'jsonrpc' => self::JSON_RPC_VERSION,
            'method' => $method,
            'params' => $params,
        ]);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public function sendResponse(int|string $id, array $result): void
    {
        $this->writeLine([
            'jsonrpc' => self::JSON_RPC_VERSION,
            'id' => $id,
            'result' => $result,
        ]);
    }

    public function pump(): AcpPumpResultData
    {
        if ($this->process === null) {
            return new AcpPumpResultData([], [], [], false, null);
        }

        $running = $this->process->isRunning();
        $chunk = $this->process->getIncrementalOutput();
        $stderr = $this->process->getIncrementalErrorOutput();

        if ($chunk !== '') {
            $this->stdoutBuffer .= $chunk;
        }

        $responses = [];
        $notifications = [];
        $requests = [];

        foreach ($this->drainCompleteLines(! $running) as $line) {
            try {
                $decoded = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }

            if (! is_array($decoded)) {
                continue;
            }

            $hasMethod = isset($decoded['method']) && is_string($decoded['method']);
            $hasId = array_key_exists('id', $decoded) && $decoded['id'] !== null;

            if ($hasMethod && $hasId) {
                $requests[] = $decoded;

                continue;
            }

            if ($hasMethod) {
                $notifications[] = $decoded;

                continue;
            }

            if ($hasId) {
                $responses[] = $decoded;
            }
        }

        return new AcpPumpResultData(
            responses: $responses,
            notifications: $notifications,
            requests: $requests,
            running: $running,
            exitCode: $running ? null : $this->process->getExitCode(),
            stderrOutput: $stderr,
        );
    }

    public function isRunning(): bool
    {
        return $this->process !== null && $this->process->isRunning();
    }

    public function stop(): void
    {
        if ($this->inputStream !== null && ! $this->inputStream->isClosed()) {
            $this->inputStream->close();
        }

        if ($this->process !== null && $this->process->isRunning()) {
            $this->process->stop(2);
        }
    }

    /**
     * @return list<string>
     */
    private function drainCompleteLines(bool $flushTrailing): array
    {
        $lines = [];

        while (($newlinePos = strpos($this->stdoutBuffer, "\n")) !== false) {
            $line = substr($this->stdoutBuffer, 0, $newlinePos);
            $this->stdoutBuffer = substr($this->stdoutBuffer, $newlinePos + 1);
            $trimmed = rtrim($line, "\r");

            if ($trimmed !== '') {
                $lines[] = $trimmed;
            }
        }

        if ($flushTrailing) {
            $trailing = trim($this->stdoutBuffer);
            $this->stdoutBuffer = '';

            if ($trailing !== '') {
                $lines[] = $trailing;
            }
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function writeLine(array $message): void
    {
        if ($this->inputStream === null || $this->inputStream->isClosed()) {
            throw new RuntimeException('ACP process stdin stream is closed.');
        }

        $encoded = json_encode($message, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->inputStream->write($encoded."\n");
    }
}
