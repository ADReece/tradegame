<?php

use App\Game\GameException;
use App\Http\Middleware\ActAsDiscordUser;
use App\Http\Middleware\EnsureCharacter;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Private channel auth for websockets works for cookie (web client) and token (mobile, bot) clients.
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum']])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->trustProxies(at: '*');
        // Guests hitting a web route go to the client's login page; API calls get a JSON 401.
        $middleware->redirectGuestsTo('/login');
        $middleware->alias([
            'act-as-discord' => ActAsDiscordUser::class,
            'character' => EnsureCharacter::class,
            'admin' => \App\Http\Middleware\EnsureAdmin::class,
            'bot-token' => \App\Http\Middleware\EnsureBotToken::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        // Game rules the player broke: show them the message. Not a server error, so don't log it.
        $exceptions->dontReport(GameException::class);
        $exceptions->render(fn (GameException $e) => response()->json(['message' => $e->getMessage()], 422));
    })->create();
