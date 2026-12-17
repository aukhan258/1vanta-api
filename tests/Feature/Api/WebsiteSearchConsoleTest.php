<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Models\Website;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WebsiteSearchConsoleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite.driver' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');

        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
    }

    public function test_admin_can_connect_search_console_with_one_time_state_and_encrypted_tokens(): void
    {
        $this->configureOAuth();
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'admin_id' => $admin->id,
        ]);

        $startResponse = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/search-console/connect")
            ->assertOk();

        $authorizationUrl = $startResponse->json('authorization_url');
        parse_str((string) parse_url($authorizationUrl, PHP_URL_QUERY), $query);
        $this->assertSame('client-id', $query['client_id']);
        $this->assertSame('https://www.googleapis.com/auth/webmasters.readonly', $query['scope']);
        $this->assertSame(
            'https://api.example.test/api/oauth/google/search-console/callback',
            $query['redirect_uri'],
        );
        $this->assertNotEmpty($query['state']);

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'access-token-secret',
                'refresh_token' => 'refresh-token-secret',
                'expires_in' => 3600,
                'scope' => 'https://www.googleapis.com/auth/webmasters.readonly',
            ]),
        ]);

        $this->get('/api/oauth/google/search-console/callback?'.http_build_query([
            'code' => 'authorization-code',
            'state' => $query['state'],
        ]))
            ->assertOk()
            ->assertHeader('content-type', 'text/html; charset=UTF-8')
            ->assertSee('google-search-console-oauth')
            ->assertSee('"websiteId":"'.$website->id.'"', false)
            ->assertSee('"status":"connected"', false)
            ->assertSee('https://app.example.test', false)
            ->assertSee('window.opener.postMessage', false);

        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://oauth2.googleapis.com/token'
            && $request['code'] === 'authorization-code'
            && $request['redirect_uri'] === 'https://api.example.test/api/oauth/google/search-console/callback'
            && $request['grant_type'] === 'authorization_code');

        $connection = $website->searchConsoleConnection()->firstOrFail();
        $this->assertSame('access-token-secret', $connection->access_token);
        $this->assertSame('refresh-token-secret', $connection->refresh_token);
        $this->assertNotSame(
            'access-token-secret',
            DB::table('website_search_console_connections')
                ->where('website_id', $website->id)
                ->value('access_token'),
        );

        $this->getJson("/api/websites/{$website->id}/search-console")
            ->assertOk()
            ->assertJsonPath('configured', true)
            ->assertJsonPath('connected', true);

        $this->get('/api/oauth/google/search-console/callback?'.http_build_query([
            'code' => 'authorization-code',
            'state' => $query['state'],
        ]))->assertBadRequest();
    }

    public function test_unconfigured_oauth_returns_an_explicit_error(): void
    {
        config([
            'services.google_search_console.client_id' => null,
            'services.google_search_console.client_secret' => null,
            'services.google_search_console.frontend_url' => null,
        ]);
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'admin_id' => $admin->id,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/search-console/connect")
            ->assertServiceUnavailable()
            ->assertJsonPath('message', 'Google Search Console OAuth is not configured on the server.');
    }

    public function test_non_owner_cannot_start_search_console_connection(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $member = User::factory()->create(['role_id' => 3]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'admin_id' => $admin->id,
        ]);
        $this->configureOAuth();

        $this->actingAs($member, 'sanctum')
            ->postJson("/api/websites/{$website->id}/search-console/connect")
            ->assertForbidden();
    }

    public function test_search_console_sites_are_website_scoped_and_metrics_are_available(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'domain' => 'example.com',
            'admin_id' => $admin->id,
        ]);
        $website->searchConsoleConnection()->create([
            'user_id' => $admin->id,
            'access_token' => 'access-token',
            'refresh_token' => 'refresh-token',
            'expires_at' => now()->addHour(),
            'scopes' => 'https://www.googleapis.com/auth/webmasters.readonly',
            'connected_at' => now(),
        ]);
        Http::fake(function (ClientRequest $request) {
            if ($request->url() === 'https://www.googleapis.com/webmasters/v3/sites') {
                return Http::response([
                    'siteEntry' => [
                        ['siteUrl' => 'sc-domain:example.com', 'permissionLevel' => 'siteOwner'],
                        ['siteUrl' => 'https://other.example/', 'permissionLevel' => 'siteOwner'],
                    ],
                ]);
            }

            if (str_contains($request->url(), '/searchAnalytics/query')) {
                return Http::response([
                    'rows' => [[
                        'keys' => ['2026-12-01'],
                        'clicks' => 10,
                        'impressions' => 100,
                        'ctr' => 0.1,
                        'position' => 3.2,
                    ]],
                ]);
            }

            return Http::response([], 404);
        });

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/websites/{$website->id}/search-console/sites")
            ->assertOk()
            ->assertJsonCount(1, 'sites')
            ->assertJsonPath('sites.0.site_url', 'sc-domain:example.com');

        $this->putJson("/api/websites/{$website->id}/search-console/site", [
            'site_url' => 'sc-domain:example.com',
        ])->assertOk();

        $this->getJson("/api/websites/{$website->id}/search-console/report")
            ->assertOk()
            ->assertJsonPath('totals.clicks', 10)
            ->assertJsonPath('totals.impressions', 100)
            ->assertJsonPath('rows.0.date', '2026-12-01');

        $this->putJson("/api/websites/{$website->id}/search-console/site", [
            'site_url' => 'https://other.example/',
        ])->assertUnprocessable();
    }

    private function configureOAuth(): void
    {
        config([
            'app.url' => 'https://api.example.test',
            'services.google_search_console.client_id' => 'client-id',
            'services.google_search_console.client_secret' => 'client-secret',
            'services.google_search_console.frontend_url' => 'https://app.example.test',
        ]);
    }
}
