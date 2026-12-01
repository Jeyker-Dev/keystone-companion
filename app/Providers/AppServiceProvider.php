<?php

namespace App\Providers;

use App\Contracts\Clock;
use App\Contracts\Sleeper;
use App\Services\AgentDetector;
use App\Services\ConfigStore;
use App\Services\SystemClock;
use App\Services\SystemSleeper;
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
        $this->app->singleton(AgentDetector::class);
        $this->app->singleton(Clock::class, SystemClock::class);
        $this->app->singleton(Sleeper::class, SystemSleeper::class);
    }
}
