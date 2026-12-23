<?php

namespace App\Services\Update;

use App\Data\ReleaseData;
use App\Exceptions\UpdateChecksumMismatchException;
use App\Exceptions\UpdateFailedException;
use Illuminate\Support\Facades\Http;

class SelfUpdater
{
    private const string CHECKSUM_PATTERN = '/^[a-f0-9]{64}$/';

    public const int BINARY_MODE = 0755;

    /**
     * @throws UpdateChecksumMismatchException when the downloaded PHAR does not match the release checksum
     * @throws UpdateFailedException when a download or the replacement fails
     */
    public function update(ReleaseData $release, string $binaryPath): void
    {
        $expected = $this->expectedChecksum($release);

        $pharResponse = Http::timeout(120)->get($release->pharUrl);

        if (! $pharResponse->successful()) {
            throw UpdateFailedException::download('keystone-companion', $release->version);
        }

        $body = $pharResponse->body();
        $actual = hash('sha256', $body);

        if (! hash_equals($expected, $actual)) {
            throw UpdateChecksumMismatchException::make($expected, $actual);
        }

        $this->replace($binaryPath, $body);
    }

    private function expectedChecksum(ReleaseData $release): string
    {
        $checksumResponse = Http::timeout(30)->get($release->checksumUrl);

        if (! $checksumResponse->successful()) {
            throw UpdateFailedException::download('the checksum file', $release->version);
        }

        $firstToken = strtolower((string) strtok(trim($checksumResponse->body()), " \t\r\n"));

        if (preg_match(self::CHECKSUM_PATTERN, $firstToken) !== 1) {
            throw UpdateFailedException::malformedChecksum($release->version);
        }

        return $firstToken;
    }

    private function replace(string $binaryPath, string $body): void
    {
        $temporaryPath = $binaryPath.'.new-'.bin2hex(random_bytes(4));

        if (file_put_contents($temporaryPath, $body) === false) {
            throw UpdateFailedException::replace('the new binary could not be written next to the installed one');
        }

        chmod($temporaryPath, self::BINARY_MODE);

        if (! rename($temporaryPath, $binaryPath)) {
            @unlink($temporaryPath);

            throw UpdateFailedException::replace('the installed binary could not be swapped');
        }
    }
}
