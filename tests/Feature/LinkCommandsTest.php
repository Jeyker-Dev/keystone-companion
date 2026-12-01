<?php

use App\Data\CompanionConfigData;
use App\Services\ConfigStore;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->configDir = createTempTestDir('keystone-companion-link-cfg');
    $this->repoDir = createTempTestDir('keystone-companion-link-repo');
    $this->nonGitDir = createTempTestDir('keystone-companion-link-plain');

    $store = new ConfigStore($this->configDir);
    $store->save(new CompanionConfigData('https://keystone.test', 'kc_link_test_token_12345'));
    $this->app->instance(ConfigStore::class, $store);

    $init = new Process(['git', 'init', '-b', 'main', $this->repoDir]);
    $init->mustRun();
});

afterEach(function (): void {
    removeTempTestDir($this->configDir ?? null);
    removeTempTestDir($this->repoDir ?? null);
    removeTempTestDir($this->nonGitDir ?? null);
});

it('links and unlinks a git repository, lists links in status, and rejects non-git directories', function (): void {
    $this->artisan('link', ['project-id' => '7', 'path' => $this->nonGitDir])
        ->expectsOutputToContain('git repository')
        ->assertExitCode(1);

    expect(app(ConfigStore::class)->load()?->links)->toBe([]);

    $this->artisan('link', ['project-id' => '7', 'path' => $this->repoDir])
        ->expectsOutputToContain('Linked project #7')
        ->assertExitCode(0);

    $loaded = app(ConfigStore::class)->load();
    expect($loaded)->not->toBeNull()
        ->and($loaded->links)->toBe([7 => realpath($this->repoDir)]);

    if (PHP_OS_FAMILY !== 'Windows') {
        expect(fileperms(app(ConfigStore::class)->path()) & 0777)->toBe(0600);
    }

    Http::fake([
        'https://keystone.test/api/companion/me' => Http::response([
            'device' => ['id' => 1, 'name' => 'dev-laptop', 'platform' => 'linux', 'version' => '0.2.0'],
            'user' => ['display_name' => 'jeyker'],
        ], 200),
    ]);

    $this->artisan('status')
        ->expectsOutputToContain('#7 -> '.realpath($this->repoDir))
        ->doesntExpectOutputToContain('kc_link_test_token_12345')
        ->assertExitCode(0);

    $this->artisan('unlink', ['project-id' => '7'])
        ->expectsOutputToContain('Unlinked project #7')
        ->assertExitCode(0);

    expect(app(ConfigStore::class)->load()?->links)->toBe([]);
});

it('sends linked_project_ids on heartbeat without ever sending local paths', function (): void {
    $this->artisan('link', ['project-id' => '12', 'path' => $this->repoDir])
        ->assertExitCode(0);

    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response([
            'heartbeat_interval' => 15,
            'jobs' => [],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])
        ->assertExitCode(0);

    $repoRealPath = realpath($this->repoDir);

    Http::assertSent(function (Request $request) use ($repoRealPath): bool {
        if ($request->url() !== 'https://keystone.test/api/companion/heartbeat') {
            return false;
        }

        $body = $request->body();

        return $request['linked_project_ids'] === [12]
            && ! str_contains($body, (string) $repoRealPath);
    });
});

it('sends an empty linked_project_ids array on heartbeat when no projects are linked', function (): void {
    Http::fake([
        'https://keystone.test/api/companion/heartbeat' => Http::response([
            'heartbeat_interval' => 15,
            'jobs' => [],
        ], 200),
    ]);

    $this->artisan('run', ['--max-cycles' => 1])
        ->assertExitCode(0);

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://keystone.test/api/companion/heartbeat'
            && $request['linked_project_ids'] === [];
    });
});
