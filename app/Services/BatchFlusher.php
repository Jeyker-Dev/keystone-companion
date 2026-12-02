<?php

namespace App\Services;

use App\Exceptions\ServerRequestException;

class BatchFlusher
{
    /**
     * Send queued items in bounded batches, preserving unsent items on transient errors.
     *
     * @template T
     *
     * @param  list<T>  $queue
     * @param  callable(list<T>): void  $sender
     * @param  (callable(T): int)|null  $byteLength
     */
    public static function flush(
        array &$queue,
        int $maxBatchSize,
        callable $sender,
        ?int $maxBatchBytes = null,
        ?callable $byteLength = null,
    ): void {
        while ($queue !== []) {
            $batch = self::nextBatch($queue, $maxBatchSize, $maxBatchBytes, $byteLength);

            try {
                $sender($batch);
            } catch (ServerRequestException $exception) {
                if ($exception->isTransient()) {
                    return;
                }

                throw $exception;
            }

            array_splice($queue, 0, count($batch));
        }
    }

    /**
     * Flush remaining queued items before reporting terminal state, retrying transient errors up to maxAttempts.
     *
     * @template T
     *
     * @param  list<T>  $queue
     * @param  callable(list<T>): void  $sender
     * @param  (callable(T): int)|null  $byteLength
     */
    public static function flushFinal(
        array &$queue,
        int $maxBatchSize,
        int $maxAttempts,
        callable $sender,
        ?int $maxBatchBytes = null,
        ?callable $byteLength = null,
    ): void {
        $remainingAttempts = $maxAttempts;

        while ($queue !== [] && $remainingAttempts > 0) {
            $remainingAttempts--;

            try {
                self::flush($queue, $maxBatchSize, $sender, $maxBatchBytes, $byteLength);
            } catch (ServerRequestException) {
                break;
            }
        }
    }

    /**
     * @template T
     *
     * @param  list<T>  $queue
     * @param  (callable(T): int)|null  $byteLength
     * @return list<T>
     */
    private static function nextBatch(
        array $queue,
        int $maxBatchSize,
        ?int $maxBatchBytes,
        ?callable $byteLength,
    ): array {
        if ($maxBatchBytes === null || $byteLength === null) {
            return array_slice($queue, 0, $maxBatchSize);
        }

        $batch = [];
        $totalBytes = 0;

        foreach ($queue as $item) {
            $itemBytes = $byteLength($item);

            if ($batch !== [] && ($totalBytes + $itemBytes > $maxBatchBytes || count($batch) >= $maxBatchSize)) {
                break;
            }

            $batch[] = $item;
            $totalBytes += $itemBytes;

            if (count($batch) >= $maxBatchSize) {
                break;
            }
        }

        return $batch;
    }
}
