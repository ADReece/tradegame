<?php

namespace App\Providers;

use App\Game\Balance;
use App\Game\BalanceSettings;
use App\Game\RandomRng;
use App\Game\Rng;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Response as OpenApiResponse;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\RouteInfo;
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
            ->withDocumentTransformers(function (OpenApi $openApi): void {
                $openApi->info->title = 'tradeGame Gameserver API';
            })
            ->withOperationTransformers(function (Operation $operation, RouteInfo $routeInfo): void {
                $middleware = $routeInfo->route->gatherMiddleware();
                $existing = collect($operation->responses ?? [])->map(fn ($r) => (string) ($r->code ?? ''))->all();
                $messageSchema = fn () => Schema::fromType(
                    (new ObjectType)->addProperty('message', new StringType)->setRequired(['message'])
                );
                $discordForbiddenSchema = fn () => Schema::fromType(
                    (new ObjectType)
                        ->addProperty('message', new StringType)
                        ->addProperty('error', (new StringType)->setDescription('Machine-readable error code (e.g. `not_linked` when the Discord user is not linked to a tradeGame account).'))
                        ->addProperty('link_url', (new StringType)->format('uri')->setDescription('URL where the Discord user can link their tradeGame account (present when `error` is `not_linked`).'))
                        ->setRequired(['message'])
                );

                if (in_array('auth:sanctum', $middleware, true) && ! in_array('401', $existing, true)) {
                    $operation->addResponse(
                        OpenApiResponse::make(401)
                            ->setDescription('Unauthenticated. Provide a valid Sanctum session cookie or Bearer token.')
                            ->setContent('application/json', $messageSchema())
                    );
                }

                if (! in_array('403', $existing, true)) {
                    $forbiddenSchema = in_array('act-as-discord', $middleware, true)
                        ? $discordForbiddenSchema()
                        : $messageSchema();

                    if (in_array('admin', $middleware, true)) {
                        $operation->addResponse(
                            OpenApiResponse::make(403)
                                ->setDescription('Forbidden. Requires an admin user via browser session or Discord bot impersonation (personal API tokens are rejected).')
                                ->setContent('application/json', $forbiddenSchema)
                        );
                    } elseif (in_array('bot-token', $middleware, true)) {
                        $operation->addResponse(
                            OpenApiResponse::make(403)
                                ->setDescription('Forbidden. Requires the Discord bot Sanctum token with the `discord:act` ability.')
                                ->setContent('application/json', $forbiddenSchema)
                        );
                    } elseif (in_array('character', $middleware, true)) {
                        $operation->addResponse(
                            OpenApiResponse::make(403)
                                ->setDescription('Forbidden. Account has no character, or the Discord user in `X-Discord-User-Id` is not linked to a tradeGame account.')
                                ->setContent('application/json', $forbiddenSchema)
                        );
                    }
                }
            });
    }
}
