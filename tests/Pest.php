<?php

use App\Contracts\ProcessRunner;
use App\Contracts\ReleaseSource;
use App\Contracts\ServiceManager;
use App\Data\CompanionConfigData;
use App\Data\ProcessResultData;
use App\Data\ReleaseData;
use App\Services\CompanionVersion;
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

        $this->isolatedDataDir = createTempTestDir('keystone-companion-test-data');
        putenv(CompanionConfigData::DATA_DIR_ENV_KEY.'='.$this->isolatedDataDir);

        $this->app->instance(ReleaseSource::class, new class implements ReleaseSource
        {
            public function latest(): ReleaseData
            {
                return new ReleaseData(CompanionVersion::current(), 'https://downloads.test/phar', 'https://downloads.test/sha');
            }
        });
    })
    ->afterEach(function (): void {
        putenv(CompanionConfigData::DATA_DIR_ENV_KEY);
        removeTempTestDir($this->isolatedDataDir ?? null);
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
