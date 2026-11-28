<?php

use App\Data\CompanionConfigData;
use App\Services\ConfigStore;

beforeEach(function (): void {
    $this->tempRoot = createTempTestDir('keystone-companion-config');
});

afterEach(function (): void {
    removeTempTestDir($this->tempRoot ?? null);
});

it('writes config.json atomically with 0600 permissions inside a 0700 directory on POSIX', function (): void {
    $configDir = $this->tempRoot.'/keystone-companion';
    $store = new ConfigStore($configDir);

    $store->save(new CompanionConfigData(
        server: 'https://keystone.example.test',
        token: 'kc_secret_token_value_1234567890',
    ));

    $configPath = $store->path();

    expect(is_file($configPath))->toBeTrue();

    if (PHP_OS_FAMILY !== 'Windows') {
        $dirPerms = fileperms($configDir) & 0777;
        $filePerms = fileperms($configPath) & 0777;

        expect($dirPerms)->toBe(0700)
            ->and($filePerms)->toBe(0600);
    }

    $loaded = $store->load();

    expect($loaded)->not->toBeNull()
        ->and($loaded->server)->toBe('https://keystone.example.test')
        ->and($loaded->token)->toBe('kc_secret_token_value_1234567890');

    expect($store->delete())->toBeTrue()
        ->and($store->load())->toBeNull()
        ->and($store->delete())->toBeFalse();
});
