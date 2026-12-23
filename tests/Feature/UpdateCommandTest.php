<?php

use App\Contracts\InstalledBinary;
use App\Contracts\ReleaseSource;
use App\Contracts\ServiceManager;
use App\Data\CompanionConfigData;
use App\Data\ReleaseData;
use App\Data\ServiceDefinitionData;
use App\Data\ServiceStatusData;
use App\Services\CompanionVersion;
use App\Services\ConfigStore;
use App\Services\Update\RunningJobMarker;
use Illuminate\Support\Facades\Http;

const UPDATE_PHAR_URL = 'https://downloads.test/keystone-companion';
const UPDATE_CHECKSUM_URL = 'https://downloads.test/keystone-companion.sha256';
const UPDATE_NEW_PHAR = 'NEW-PHAR-CONTENT';

function bindUpdateRelease(string $version): void
{
    app()->instance(ReleaseSource::class, new class($version) implements ReleaseSource
    {
        public function __construct(private readonly string $version) {}

        public function latest(): ReleaseData
        {
            return new ReleaseData($this->version, UPDATE_PHAR_URL, UPDATE_CHECKSUM_URL);
        }
    });
}

function bindInstalledBinary(?string $path): void
{
    app()->instance(InstalledBinary::class, new class($path) implements InstalledBinary
    {
        public function __construct(private readonly ?string $path) {}

        public function path(): ?string
        {
            return $this->path;
        }
    });
}

function bindRecordingServiceManager(): object
{
    $manager = new class implements ServiceManager
    {
        public int $installs = 0;

        public function isSupported(): bool
        {
            return true;
        }

        public function unitPath(): string
        {
            return '/tmp/keystone-companion.service';
        }

        public function isInstalled(): bool
        {
            return true;
        }

        public function install(ServiceDefinitionData $definition): void
        {
            $this->installs++;
        }

        public function status(): ServiceStatusData
        {
            return new ServiceStatusData(supported: true, installed: true, running: true, path: '/tmp/keystone-companion.service');
        }

        public function uninstall(): void {}

        public function logsHint(): string
        {
            return 'journalctl';
        }
    };

    app()->instance(ServiceManager::class, $manager);

    return $manager;
}

beforeEach(function (): void {
    $this->dataDir = createTempTestDir('keystone-companion-update-data');
    $this->binaryDir = createTempTestDir('keystone-companion-update-bin');
    $this->binaryPath = $this->binaryDir.'/keystone-companion';
    file_put_contents($this->binaryPath, 'OLD-PHAR-CONTENT');
    chmod($this->binaryPath, 0644);

    $this->app->instance(ConfigStore::class, new ConfigStore(null, $this->dataDir));
    app(ConfigStore::class)->save(new CompanionConfigData('https://keystone.test', 'kc_test_token_12345'));

    bindInstalledBinary($this->binaryPath);
});

afterEach(function (): void {
    removeTempTestDir($this->dataDir ?? null);
    removeTempTestDir($this->binaryDir ?? null);
});

function fakeGitHubDownloads(string $pharBody, string $checksumLine, int $pharStatus = 200): void
{
    Http::fake([
        UPDATE_PHAR_URL => Http::response($pharBody, $pharStatus),
        UPDATE_CHECKSUM_URL => Http::response($checksumLine),
    ]);
}

it('refuses to update while a job is running on this computer', function (): void {
    bindUpdateRelease('9.9.9');
    fakeGitHubDownloads(UPDATE_NEW_PHAR, hash('sha256', UPDATE_NEW_PHAR).'  keystone-companion');
    $manager = bindRecordingServiceManager();
    app(RunningJobMarker::class)->sync(true);

    $this->artisan('update')
        ->expectsOutputToContain('A job is running')
        ->assertFailed();

    expect(file_get_contents($this->binaryPath))->toBe('OLD-PHAR-CONTENT')
        ->and($manager->installs)->toBe(0);
});

it('refuses when the command is not running from the installed PHAR', function (): void {
    bindInstalledBinary(null);
    bindUpdateRelease('9.9.9');

    $this->artisan('update')
        ->expectsOutputToContain('installed PHAR')
        ->assertFailed();
});

it('does nothing when the installed version is already the latest', function (): void {
    bindUpdateRelease(CompanionVersion::current());
    Http::fake();

    $this->artisan('update')
        ->expectsOutputToContain('up to date')
        ->assertSuccessful();

    Http::assertNothingSent();
    expect(file_get_contents($this->binaryPath))->toBe('OLD-PHAR-CONTENT');
});

it('replaces the binary only after the checksum matches and restarts the service', function (): void {
    bindUpdateRelease('9.9.9');
    fakeGitHubDownloads(UPDATE_NEW_PHAR, hash('sha256', UPDATE_NEW_PHAR).'  keystone-companion');
    $manager = bindRecordingServiceManager();

    $this->artisan('update')
        ->expectsOutputToContain('Updated to v9.9.9')
        ->assertSuccessful();

    expect(file_get_contents($this->binaryPath))->toBe(UPDATE_NEW_PHAR)
        ->and(fileperms($this->binaryPath) & 0777)->toBe(0755)
        ->and($manager->installs)->toBe(1);
});

it('keeps the current binary when the checksum does not match', function (): void {
    bindUpdateRelease('9.9.9');
    fakeGitHubDownloads(UPDATE_NEW_PHAR, str_repeat('0', 64).'  keystone-companion');
    $manager = bindRecordingServiceManager();

    $this->artisan('update')
        ->expectsOutputToContain('Checksum mismatch')
        ->assertFailed();

    expect(file_get_contents($this->binaryPath))->toBe('OLD-PHAR-CONTENT')
        ->and($manager->installs)->toBe(0);
});

it('keeps the current binary when the download fails', function (): void {
    bindUpdateRelease('9.9.9');
    fakeGitHubDownloads('', hash('sha256', UPDATE_NEW_PHAR).'  keystone-companion', 500);
    $manager = bindRecordingServiceManager();

    $this->artisan('update')
        ->expectsOutputToContain('Could not download')
        ->assertFailed();

    expect(file_get_contents($this->binaryPath))->toBe('OLD-PHAR-CONTENT')
        ->and($manager->installs)->toBe(0);
});
