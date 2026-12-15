<?php

use App\Data\CompanionConfigData;
use App\Exceptions\CorruptedConfigException;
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

it('loads a valid setup list and keeps the setup of another project', function (): void {
    $configDir = $this->tempRoot.'/keystone-companion';
    mkdir($configDir, 0700, true);
    $store = new ConfigStore($configDir);

    file_put_contents($store->path(), json_encode([
        'server' => 'https://keystone.example.test',
        'token' => 'kc_secret_token_value_1234567890',
        'links' => ['1' => '/tmp/repo-one', '2' => '/tmp/repo-two'],
        'setup' => [
            '1' => ['composer', 'install', '--no-interaction', '--no-progress'],
            '2' => ['pnpm', 'install', '--frozen-lockfile'],
        ],
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

    $loaded = $store->load();

    expect($loaded)->not->toBeNull()
        ->and($loaded->setup)->toBe([
            1 => ['composer', 'install', '--no-interaction', '--no-progress'],
            2 => ['pnpm', 'install', '--frozen-lockfile'],
        ]);

    $updated = $loaded->withSetup(1, ['composer', 'install']);
    $updated = $updated->withLink(3, '/tmp/repo-three')->withoutLink(3);
    $store->save($updated);

    $reloaded = $store->load();

    expect($reloaded)->not->toBeNull()
        ->and($reloaded->setup)->toBe([
            1 => ['composer', 'install'],
            2 => ['pnpm', 'install', '--frozen-lockfile'],
        ]);
});

it('rejects invalid setup values in config.json with a clear error', function (mixed $invalidSetup): void {
    $configDir = $this->tempRoot.'/keystone-companion';
    mkdir($configDir, 0700, true);
    $store = new ConfigStore($configDir);

    file_put_contents($store->path(), json_encode([
        'server' => 'https://keystone.example.test',
        'token' => 'kc_secret_token_value_1234567890',
        'setup' => $invalidSetup,
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

    expect(fn () => $store->load())
        ->toThrow(CorruptedConfigException::class, 'setup');
})->with([
    'non-array top-level setup' => ['composer install'],
    'string value for project' => [['1' => 'composer install']],
    'empty list for project' => [['1' => []]],
    'associative map for project' => [['1' => ['cmd' => 'composer']]],
    'non-string item in list' => [['1' => ['composer', 123]]],
    'path separator in program name' => [['1' => ['/usr/bin/composer', 'install']]],
    'shell string with spaces in program name' => [['1' => ['composer install']]],
]);
