<?php

use Dedoc\Scramble\Http\Middleware\RestrictedDocsAccess;
use Dedoc\Scramble\OpenApiVersion;
use Dedoc\Scramble\SecurityDocumentation\MiddlewareAuthSecurityStrategy;

return [
    'api_path' => 'api',

    'api_domain' => null,

    'export_path' => 'api.json',

    'cache' => [
        'key' => 'scramble.openapi',
        'store' => 'file',
    ],

    'openapi_version' => OpenApiVersion::V3_1,

    'info' => [
        'version' => env('API_VERSION', '1.0.0'),

        'description' => <<<'MD'
Public REST API for the **tradeGame** gameserver (`/api/v1`).

- **Interactive documentation:** `/docs/api`
- **Machine-readable OpenAPI 3.1 spec:** `/docs/api.json`

## Authentication

Protected endpoints require authentication via Laravel Sanctum (`auth:sanctum`) and display **Security: Bearer** in their operation panel. Public endpoints (`GET /v1/game`, `GET /v1/bestiary`, `POST /v1/auth/register`, `POST /v1/auth/login`, and `POST /v1/webhooks/stripe`) require no authentication.

1. **Bearer Personal Access Token (scripts, bots, mobile):** Pass `Authorization: Bearer <token>`. Obtain a token by sending `device_name` to `POST /api/v1/auth/login` or `POST /api/v1/auth/register`, or create one from Settings (`POST /api/v1/tokens`) if you sign in via Discord.
2. **Sanctum Session Cookie (same-origin web client):** Request `GET /sanctum/csrf-cookie`, then call `POST /api/v1/auth/login` without `device_name`.
3. **Discord Bot Impersonation:** Requests authenticated with a bot token holding the `discord:act` ability may pass `X-Discord-User-Id: <snowflake>` to act as the linked tradeGame player. If the Discord account is not linked, the server returns `403` with `{"error": "not_linked", "link_url": "..."}`.
4. **Admin Routes (`/v1/admin/*`):** Require an admin user authenticated via browser session cookie or Discord bot impersonation. Personal API tokens are rejected with `403`.
5. **Bot-Only Routes (`/v1/discord/guilds*`):** Require a Sanctum token with the `discord:act` ability.

## Rate Limits

| Limiter | Scope | Limit |
| --- | --- | --- |
| `auth` | `POST /v1/auth/register`, `POST /v1/auth/login` | 10 requests / minute per IP |
| `game` | All signed-in `/v1/*` and `/v1/discord/guilds*` routes | 120 requests / minute per user (or IP + `X-Discord-User-Id`) |
| `chat` | `POST /v1/chat` | 30 requests / minute per user |

## Error Responses

All `/api/*` routes return JSON errors even without an `Accept: application/json` header:

- `400 Bad Request` — Malformed `X-Discord-User-Id` header or invalid `Stripe-Signature` header.
- `401 Unauthorized` — Missing or invalid authentication (`{"message": "Unauthenticated."}`).
- `403 Forbidden` — Missing character, non-admin caller, personal API token on an admin or token-management route, non-bot token on a bot route, or unlinked Discord account.
- `404 Not Found` — Requested player, item, auction, trade, raid, or resource does not exist.
- `422 Unprocessable Entity` — Either Laravel validation errors (`{"message": "...", "errors": {"field": ["..."]}}`) or game-rule violations (`{"message": "..."}`, e.g. insufficient energy, silver, or gold).
- `429 Too Many Requests` — Rate limit exceeded.

## Real-Time WebSockets (Laravel Reverb)

Connect via Pusher-compatible WebSocket at `wss://<host>/app/<reverb-app-key>`. Private channels authenticate at `POST /api/broadcasting/auth` using either a Sanctum session cookie or Bearer token:

- **Public channels:** `chat.world`, `raids`
- **Private channels:** `private-users.{id}` (whispers, guild chat, notifications), `private-discord.alerts` (Discord bot token with `discord:act` only)
MD,
    ],

    'ui' => [
        'title' => 'tradeGame API Documentation',
    ],

    'dev_tools' => [
        'enabled' => env('SCRAMBLE_DEV_TOOLS', env('APP_DEBUG', false)),
    ],

    'renderer' => 'elements',

    'renderers' => [
        'elements' => [
            'view' => 'scramble::docs',
            'theme' => 'light',
            'hideTryIt' => false,
            'hideSchemas' => false,
            'logo' => '',
            'tryItCredentialsPolicy' => 'include',
            'layout' => 'responsive',
            'router' => 'hash',
        ],
        'scalar' => [
            'view' => 'scramble::scalar',
            'cdn' => 'https://cdn.jsdelivr.net/npm/@scalar/api-reference',
            'theme' => 'laravel',
            'proxyUrl' => 'https://proxy.scalar.com',
            'darkMode' => false,
            'showDeveloperTools' => 'never',
            'agent' => ['disabled' => true],
            'credentials' => 'include',
        ],
        'fabric' => [
            'view' => 'scramble::fabric',
        ],
    ],

    'servers' => null,

    'enum_cases_description_strategy' => 'description',

    'enum_cases_names_strategy' => false,

    'enum_cases_auto_description_strategy' => false,

    'flatten_deep_query_parameters' => true,

    'middleware' => [
        'web',
        RestrictedDocsAccess::class,
    ],

    'extensions' => [],

    'security_strategy' => MiddlewareAuthSecurityStrategy::class,
];
