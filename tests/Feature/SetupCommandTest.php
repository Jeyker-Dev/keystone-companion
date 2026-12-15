<?php

use App\Data\CompanionConfigData;
use App\Services\ConfigStore;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->configDir = createTempTestDir('keystone-companion-setup-cfg');
    $this->repoDir = createTempTestDir('keystone-companion-setup-repo');

    $init = new Process(['git', 'init', '-b', 'main', $this->repoDir]);
    $init->mustRun();

    $store = new ConfigStore($this->configDir);
    $store->save(new CompanionConfigData(
        server: 'https://keystone.test',
        token: 'kc_setup_secret_token_12345',
        links: [7 => realpath($this->repoDir)],
    ));
    $this->app->instance(ConfigStore::class, $store);
});

afterEach(function (): void {
    removeTempTestDir($this->configDir ?? null);
    removeTempTestDir($this->repoDir ?? null);
});

it('sets, prints, and clears a setup command for a linked project without leaking secrets', function (): void {
    $this->artisan('setup 7 -- composer install --no-interaction --no-progress')
        ->expectsOutputToContain('["composer","install","--no-interaction","--no-progress"]')
        ->doesntExpectOutputToContain('kc_setup_secret_token_12345')
        ->assertExitCode(0);

    $loaded = app(ConfigStore::class)->load();
    expect($loaded)->not->toBeNull()
        ->and($loaded->setup)->toBe([
            7 => ['composer', 'install', '--no-interaction', '--no-progress'],
        ]);

    $this->artisan('setup 7')
        ->expectsOutputToContain('["composer","install","--no-interaction","--no-progress"]')
        ->doesntExpectOutputToContain('kc_setup_secret_token_12345')
        ->assertExitCode(0);

    $this->artisan('setup 7 --clear')
        ->expectsOutputToContain('Cleared setup command for project #7')
        ->doesntExpectOutputToContain('kc_setup_secret_token_12345')
        ->assertExitCode(0);

    $afterClear = app(ConfigStore::class)->load();
    expect($afterClear)->not->toBeNull()
        ->and($afterClear->setup)->toBe([]);
});

it('refuses setup for a project that is not linked and writes nothing', function (): void {
    $before = file_get_contents(app(ConfigStore::class)->path());

    $this->artisan('setup 99 -- composer install')
        ->expectsOutputToContain('not linked')
        ->assertExitCode(1);

    expect(file_get_contents(app(ConfigStore::class)->path()))->toBe($before);

    $this->artisan('setup 99')
        ->expectsOutputToContain('not linked')
        ->assertExitCode(1);

    $this->artisan('setup 99 --clear')
        ->expectsOutputToContain('not linked')
        ->assertExitCode(1);

    expect(file_get_contents(app(ConfigStore::class)->path()))->toBe($before);
});

it('rejects invalid setup program names and conflicting flags without modifying config', function (): void {
    $before = file_get_contents(app(ConfigStore::class)->path());

    $this->artisan('setup 7 -- /usr/bin/composer install')
        ->expectsOutputToContain('path separators')
        ->assertExitCode(1);

    $this->artisan('setup 7 -- "composer install"')
        ->expectsOutputToContain('whitespace')
        ->assertExitCode(1);

    $this->artisan('setup 7 --clear -- composer install')
        ->expectsOutputToContain('Cannot combine --clear')
        ->assertExitCode(1);

    expect(file_get_contents(app(ConfigStore::class)->path()))->toBe($before);
});
