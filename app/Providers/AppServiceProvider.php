<?php

namespace App\Providers;

use App\Contracts\Clock;
use App\Contracts\InstalledBinary;
use App\Contracts\ProcessRunner;
use App\Contracts\ReleaseSource;
use App\Contracts\ServiceManager;
use App\Contracts\Sleeper;
use App\Contracts\Terminal;
use App\Services\AgentDetector;
use App\Services\AgentModelDiscovery;
use App\Services\ConfigStore;
use App\Services\Service\ServiceDefinitionResolver;
use App\Services\Service\ServiceManagerFactory;
use App\Services\SymfonyProcessRunner;
use App\Services\SystemClock;
use App\Services\SystemSleeper;
use App\Services\SystemTerminal;
use App\Services\Update\GitHubReleaseSource;
use App\Services\Update\PharInstalledBinary;
use App\Services\WorktreeSetupRunner;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        //
    }

    public function register(): void
    {
        $this->app->singleton(HttpFactory::class, static fn (): HttpFactory => new HttpFactory);
        $this->app->singleton(ConfigStore::class);
        $this->app->singleton(ReleaseSource::class, GitHubReleaseSource::class);
        $this->app->singleton(InstalledBinary::class, PharInstalledBinary::class);
        $this->app->singleton(WorktreeSetupRunner::class);
        $this->app->singleton(AgentDetector::class);
        $this->app->singleton(AgentModelDiscovery::class);
        $this->app->singleton(Clock::class, SystemClock::class);
        $this->app->singleton(Sleeper::class, SystemSleeper::class);
        $this->app->singleton(ProcessRunner::class, SymfonyProcessRunner::class);
        $this->app->singleton(Terminal::class, SystemTerminal::class);
        $this->app->singleton(ServiceDefinitionResolver::class);
        $this->app->singleton(
            ServiceManager::class,
            static fn ($app): ServiceManager => ServiceManagerFactory::forOsFamily(
                PHP_OS_FAMILY,
                $app->make(ProcessRunner::class),
            ),
        );
    }
}
