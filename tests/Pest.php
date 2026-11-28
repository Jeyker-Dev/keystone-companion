<?php

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class)
    ->beforeEach(function (): void {
        Http::preventStrayRequests();
    })
    ->in('Feature', 'Unit');

function createTempTestDir(string $prefix): string
{
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.$prefix.'-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);

    return $dir;
}

function removeTempTestDir(?string $dir): void
{
    if (! is_string($dir) || ! is_dir($dir)) {
        return;
    }

    $entries = scandir($dir);
    if (! is_array($entries)) {
        return;
    }

    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $path = $dir.DIRECTORY_SEPARATOR.$entry;

        if (is_dir($path)) {
            removeTempTestDir($path);
        } else {
            @unlink($path);
        }
    }

    @rmdir($dir);
}
