<?php

use App\Data\CompanionConfigData;
use App\Services\AgentDetector;
use App\Services\ConfigStore;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->configDir = createTempTestDir('keystone-companion-status');
    $this->fakeBinDir = createTempTestDir('keystone-companion-status-bins');

    $this->app->instance(ConfigStore::class, new ConfigStore($this->configDir));
    $this->app->instance(AgentDetector::class, new AgentDetector($this->fakeBinDir));
});

afterEach(function (): void {
    removeTempTestDir($this->configDir ?? null);
    removeTempTestDir($this->fakeBinDir ?? null);
});

it('shows server, paired status, device identity, and detected agents in status without ever printing the token', function (): void {
    $secretToken = 'kc_never_print_this_token_9876543210';
    app(ConfigStore::class)->save(new CompanionConfigData('https://keystone.test', $secretToken));

    file_put_contents($this->fakeBinDir.'/gemini', "#!/bin/sh\necho '1.3.2'\n");
    chmod($this->fakeBinDir.'/gemini', 0755);

    Http::fake([
        'https://keystone.test/api/companion/me' => Http::response([
            'device' => [
                'id' => 7,
                'name' => 'jeyker-thinkpad',
                'platform' => 'linux',
                'version' => '0.1.0',
            ],
            'user' => [
                'display_name' => 'jeyker',
            ],
        ], 200),
    ]);

    $this->artisan('status')
        ->expectsOutputToContain('https://keystone.test')
        ->expectsOutputToContain('Yes')
        ->expectsOutputToContain('jeyker-thinkpad')
        ->expectsOutputToContain('jeyker')
        ->expectsOutputToContain('Gemini CLI (1.3.2)')
        ->doesntExpectOutputToContain($secretToken)
        ->assertExitCode(0);
});

it('reports unpaired status when no config file exists', function (): void {
    $this->artisan('status')
        ->expectsOutputToContain('No')
        ->assertExitCode(0);
});

it('removes the local token file on unpair and instructs the user to revoke in Settings -> Integrations', function (): void {
    $store = app(ConfigStore::class);
    $store->save(new CompanionConfigData('https://keystone.test', 'kc_token_to_remove'));

    $this->artisan('unpair')
        ->expectsOutputToContain('Settings → Integrations')
        ->assertExitCode(0);

    expect($store->load())->toBeNull()
        ->and(file_exists($store->path()))->toBeFalse();
});
