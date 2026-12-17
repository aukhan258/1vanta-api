<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Models\Website;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WebsiteAnalyticsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('b', 32)),
            'app.url' => 'https://api.example.test',
            'database.default' => 'sqlite',
            'database.connections.sqlite.driver' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'services.google_search_console.client_id' => 'client-id',
            'services.google_search_console.client_secret' => 'client-secret',
            'services.google_search_console.frontend_url' => 'https://app.example.test',
        ]);
        DB::purge('sqlite');

        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
    }

    public function test_admin_can_connect_and_select_matching_ga4_property_and_view_report(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'domain' => 'example.com',
            'admin_id' => $admin->id,
        ]);

        $connect = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/analytics/connect")
            ->assertOk();
        parse_str((string) parse_url($connect->json('authorization_url'), PHP_URL_QUERY), $oauthQuery);
        $this->assertSame('https://www.googleapis.com/auth/analytics.readonly', $oauthQuery['scope']);
        $this->assertSame(
            'https://api.example.test/api/oauth/google/search-console/callback',
            $oauthQuery['redirect_uri'],
        );

        $website->searchConsoleConnection()->create([
            'user_id' => $admin->id,
            'access_token' => 'access-token',
            'refresh_token' => 'refresh-token',
            'expires_at' => now()->addHour(),
            'scopes' => 'https://www.googleapis.com/auth/analytics.readonly',
            'connected_at' => now(),
        ]);

        Http::fake(function (ClientRequest $request) {
            if ($request->url() === 'https://analyticsadmin.googleapis.com/v1beta/accountSummaries?pageSize=200') {
                return Http::response([
                    'accountSummaries' => [[
                        'propertySummaries' => [[
                            'property' => 'properties/123456',
                            'displayName' => 'Example GA4',
                        ]],
                    ]],
                ]);
            }
            if (str_contains($request->url(), '/properties/123456/dataStreams')) {
                return Http::response([
                    'dataStreams' => [[
                        'webStreamData' => ['defaultUri' => 'https://example.com'],
                    ]],
                ]);
            }
            if (str_contains($request->url(), ':runReport')) {
                return Http::response([
                    'rows' => [[
                        'dimensionValues' => [['value' => '20261201']],
                        'metricValues' => [
                            ['value' => '12'],
                            ['value' => '15'],
                            ['value' => '30'],
                        ],
                    ]],
                    'totals' => [[
                        'metricValues' => [
                            ['value' => '12'],
                            ['value' => '15'],
                            ['value' => '30'],
                        ],
                    ]],
                ]);
            }

            return Http::response([], 404);
        });

        $this->getJson("/api/websites/{$website->id}/analytics/properties")
            ->assertOk()
            ->assertJsonPath('properties.0.property_id', '123456')
            ->assertJsonPath('properties.0.display_name', 'Example GA4');

        $this->putJson("/api/websites/{$website->id}/analytics/property", [
            'property_id' => '123456',
        ])
            ->assertOk()
            ->assertJsonPath('property_id', '123456');
        $this->assertDatabaseHas('websites', [
            'id' => $website->id,
            'google_analytics_property_id' => '123456',
        ]);

        $this->getJson("/api/websites/{$website->id}/analytics/report")
            ->assertOk()
            ->assertJsonPath('totals.active_users', 12)
            ->assertJsonPath('totals.sessions', 15)
            ->assertJsonPath('totals.page_views', 30)
            ->assertJsonPath('rows.0.date', '20261201');
    }

    public function test_ga4_property_from_another_domain_cannot_be_selected(): void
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
            'scopes' => 'https://www.googleapis.com/auth/analytics.readonly',
            'connected_at' => now(),
        ]);
        Http::fake([
            'https://analyticsadmin.googleapis.com/v1beta/properties/999/dataStreams*' => Http::response([
                'dataStreams' => [[
                    'webStreamData' => ['defaultUri' => 'https://other.example'],
                ]],
            ]),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/websites/{$website->id}/analytics/property", ['property_id' => '999'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Select a Google Analytics property whose web stream matches this website domain.');
    }
}
