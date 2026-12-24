<?php

use App\Contracts\ReleaseSource;
use App\Data\ReleaseData;
use App\Exceptions\UpdateFailedException;
use App\Services\AgentDetector;
use App\Services\CompanionVersion;
use App\Services\ConfigStore;

beforeEach(function (): void {
    $this->configDir = createTempTestDir('keystone-companion-status-notice');
    app()->instance(ConfigStore::class, new ConfigStore($this->configDir));
    app()->instance(AgentDetector::class, new AgentDetector(createTempTestDir('keystone-companion-status-bins')));
});

afterEach(function (): void {
    removeTempTestDir($this->configDir ?? null);
});

function bindReleaseSource(?string $version, ?string $failure = null): void
{
    app()->instance(ReleaseSource::class, new class($version, $failure) implements ReleaseSource
    {
        public function __construct(private readonly ?string $version, private readonly ?string $failure) {}

        public function latest(): ReleaseData
        {
            if ($this->failure !== null) {
                throw UpdateFailedException::releaseCheck($this->failure);
            }

            return new ReleaseData((string) $this->version, 'https://downloads.test/phar', 'https://downloads.test/sha');
        }
    });
}

it('shows an update notice when a newer release exists', function (): void {
    bindReleaseSource('9.9.9');

    $this->artisan('status')
        ->expectsOutputToContain('Run `keystone-companion update`')
        ->assertSuccessful();
});

it('shows no update notice when the installed version is the latest', function (): void {
    bindReleaseSource(CompanionVersion::current());

    $this->artisan('status')
        ->doesntExpectOutputToContain('is available')
        ->assertSuccessful();
});

it('still shows status when the release check fails', function (): void {
    bindReleaseSource(null, 'GitHub returned HTTP 503');

    $this->artisan('status')
        ->expectsOutputToContain('could not check for new releases')
        ->assertSuccessful();
});
