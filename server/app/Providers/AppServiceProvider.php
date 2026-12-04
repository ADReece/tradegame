<?php

namespace App\Providers;

use App\Game\Balance;
use App\Game\BalanceSettings;
use App\Game\RandomRng;
use App\Game\Rng;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use SocialiteProviders\Discord\Provider;
use SocialiteProviders\Manager\SocialiteWasCalled;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Rng::class, RandomRng::class);
        $this->app->singleton(Balance::class);
    }

    public function boot(): void
    {
        // Balance settings published from the admin panel; workers pick up new versions between jobs.
        // Not while caching config, or the overrides would be baked in as file defaults.
        if (! $this->app->runningConsoleCommand('config:cache', 'optimize')) {
            BalanceSettings::boot();
        }
        Queue::looping(fn () => BalanceSettings::boot());

        Event::listen(function (SocialiteWasCalled $event) {
            $event->extendSocialite('discord', Provider::class);
        });

        RateLimiter::for('auth', fn (Request $r) => Limit::perMinute(10)->by($r->ip()));
        // The Discord bot shares one token for everyone, so limit per acting player, not per token.
        RateLimiter::for('game', fn (Request $r) => Limit::perMinute(120)->by(($r->user()?->id ?? $r->ip()).'|'.$r->header('X-Discord-User-Id')));
        RateLimiter::for('chat', fn (Request $r) => Limit::perMinute(30)->by($r->user()?->id ?? $r->ip()));

        // API docs are public: anyone building a client (mobile, bots...) can read them.
        Gate::define('viewApiDocs', fn ($user = null) => true);

        Scramble::configure()
            ->routes(fn ($route) => str_starts_with($route->uri, 'api/v1'))
            ->withDocumentTransformers(fn (OpenApi $openApi) => $openApi->secure(SecurityScheme::http('bearer')));
    }
}
