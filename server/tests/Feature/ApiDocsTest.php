<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ApiDocsTest extends TestCase
{
    public function test_docs_root_redirects_to_interactive_api_docs_without_auth(): void
    {
        $this->get('/docs')->assertRedirect('/docs/api');
    }

    public function test_interactive_docs_and_openapi_spec_are_public_even_in_production(): void
    {
        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $this->get('/docs/api')
                ->assertOk()
                ->assertSee('tradeGame API Documentation')
                ->assertSee('elements-api', false)
                ->assertSee('tradeGame Gameserver API');

            $this->get('/docs/api.json')
                ->assertOk()
                ->assertHeader('content-type', 'application/json')
                ->assertJsonPath('info.title', 'tradeGame Gameserver API')
                ->assertJsonPath('info.version', '1.0.0')
                ->assertJsonPath('components.securitySchemes.http.scheme', 'bearer');
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    public function test_openapi_spec_covers_every_v1_route_with_summaries_descriptions_and_security(): void
    {
        $spec = $this->get('/docs/api.json')->assertOk()->json();

        $this->assertStringStartsWith('3.1', $spec['openapi'] ?? '');
        $this->assertNotEmpty($spec['info']['description'] ?? '');

        $paths = $spec['paths'] ?? [];
        $expectedPublic = [
            'get /v1/game',
            'get /v1/bestiary',
            'post /v1/auth/register',
            'post /v1/auth/login',
            'post /v1/webhooks/stripe',
        ];

        $v1Routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'api/v1'));

        $this->assertNotEmpty($v1Routes);

        foreach ($v1Routes as $route) {
            $openApiPath = '/'.ltrim(substr($route->uri(), strlen('api/')), '/');
            $this->assertArrayHasKey($openApiPath, $paths, "Missing OpenAPI path for {$route->uri()}");

            $methods = array_diff($route->methods(), ['HEAD', 'OPTIONS']);
            foreach ($methods as $method) {
                $m = strtolower($method);
                $this->assertArrayHasKey($m, $paths[$openApiPath], "Missing {$method} operation for {$openApiPath}");
                $op = $paths[$openApiPath][$m];

                $this->assertNotEmpty($op['summary'] ?? null, "Missing summary for {$method} {$openApiPath}");
                $this->assertNotEmpty($op['description'] ?? null, "Missing description for {$method} {$openApiPath}");

                $key = "{$m} {$openApiPath}";
                if (in_array($key, $expectedPublic, true)) {
                    $this->assertSame([], $op['security'] ?? null, "Public route {$key} should have empty security");
                } else {
                    $this->assertArrayNotHasKey('security', $op, "Authenticated route {$key} should inherit global bearer security");
                    $this->assertArrayHasKey('401', $op['responses'] ?? [], "Authenticated route {$key} should document 401");
                    $this->assertArrayHasKey('403', $op['responses'] ?? [], "Protected route {$key} should document 403");
                }
            }
        }

        $characterForbidden = $paths['/v1/character']['get']['responses']['403']['content']['application/json']['schema']['properties'] ?? [];
        $this->assertArrayHasKey('message', $characterForbidden);
        $this->assertArrayHasKey('error', $characterForbidden);
        $this->assertArrayHasKey('link_url', $characterForbidden);

        $rarityIdSchema = $paths['/v1/game']['get']['responses']['200']['content']['application/json']['schema']['properties']['rarities']['items']['properties']['id'] ?? [];
        $this->assertSame('integer', $rarityIdSchema['type'] ?? null);
    }
}
