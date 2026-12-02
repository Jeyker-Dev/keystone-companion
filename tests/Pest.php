<?php

use App\Contracts\ProcessRunner;
use App\Contracts\ServiceManager;
use App\Data\ProcessResultData;
use App\Services\Service\SystemdUserServiceManager;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class)
    ->beforeEach(function (): void {
        Http::preventStrayRequests();

        $fakeRunner = new class implements ProcessRunner
        {
            public function run(array $command): ProcessResultData
            {
                return new ProcessResultData(1, '', 'ProcessRunner not mocked in test');
            }
        };

        $this->app->instance(ProcessRunner::class, $fakeRunner);
        $this->app->instance(
            ServiceManager::class,
            new SystemdUserServiceManager($fakeRunner, sys_get_temp_dir().'/keystone-companion-unmocked-unit-'.bin2hex(random_bytes(4)).'.service'),
        );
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
