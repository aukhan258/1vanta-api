<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Models\Website;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WebsiteDnsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.driver' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');

        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
    }

    public function test_website_admin_can_list_and_add_records_in_the_matching_cloudflare_zone(): void
    {
        config(['services.cloudflare.api_token' => 'platform-token']);
        Http::fake(function (ClientRequest $request) {
            if ($request->url() === 'https://api.cloudflare.com/client/v4/zones/zone-id') {
                return Http::response([
                    'success' => true,
                    'result' => ['id' => 'zone-id', 'name' => 'example.com', 'status' => 'active'],
                ]);
            }

            if ($request->method() === 'GET') {
                return Http::response([
                    'success' => true,
                    'result' => [[
                        'id' => 'record-id',
                        'type' => 'A',
                        'name' => 'example.com',
                        'content' => '192.0.2.20',
                        'ttl' => 1,
                        'proxied' => true,
                    ]],
                    'result_info' => ['total_pages' => 1],
                ]);
            }

            if ($request->method() === 'POST') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        'id' => 'record-id',
                        'type' => 'A',
                        'name' => 'example.com',
                        'content' => '192.0.2.21',
                        'ttl' => 1,
                        'proxied' => true,
                    ],
                ], 201);
            }
            if ($request->method() === 'PUT') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        'id' => 'record-id',
                        'type' => 'A',
                        'name' => 'www.example.com',
                        'content' => '192.0.2.21',
                        'ttl' => 300,
                        'proxied' => false,
                    ],
                ]);
            }

            return Http::response([
                'success' => true,
                'result' => [[
                    'id' => 'record-id',
                    'type' => 'A',
                    'name' => 'example.com',
                    'content' => '192.0.2.20',
                    'ttl' => 1,
                    'proxied' => true,
                ]],
            ]);
        });

        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'domain' => 'example.com',
            'admin_id' => $admin->id,
            'domain_connection_method' => 'NAMESERVER',
            'cloudflare_zone_id' => 'zone-id',
            'cloudflare_nameservers' => ['ns1.cloudflare.com', 'ns2.cloudflare.com'],
            'connection_status' => 'connected',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/websites/{$website->id}/dns")
            ->assertOk()
            ->assertJsonPath('zone', 'example.com')
            ->assertJsonPath('records.0.id', 'record-id');

        $this->postJson("/api/websites/{$website->id}/dns/records", [
            'type' => 'A',
            'name' => '@',
            'content' => '192.0.2.21',
            'ttl' => 1,
            'proxied' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('record.id', 'record-id');

        Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.cloudflare.com/client/v4/zones/zone-id/dns_records'
            && $request['name'] === 'example.com'
            && $request['content'] === '192.0.2.21'
            && $request->hasHeader('Authorization', 'Bearer platform-token'));
    }

    public function test_cloudflare_dns_reports_missing_platform_configuration(): void
    {
        config(['services.cloudflare.api_token' => null]);
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'domain' => 'example.com',
            'admin_id' => $admin->id,
            'domain_connection_method' => 'NAMESERVER',
            'cloudflare_zone_id' => 'zone-id',
            'cloudflare_nameservers' => ['ns1.cloudflare.com', 'ns2.cloudflare.com'],
            'connection_status' => 'connected',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/websites/{$website->id}/dns")
            ->assertServiceUnavailable()
            ->assertJsonPath('configured', false);
    }

    public function test_a_record_domains_cannot_access_cloudflare_dns_management(): void
    {
        config(['services.cloudflare.api_token' => 'platform-token']);
        Http::fake();
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'domain' => 'example.com',
            'admin_id' => $admin->id,
            'domain_connection_method' => 'A_RECORD',
            'connection_status' => 'connected',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/websites/{$website->id}/dns")
            ->assertForbidden()
            ->assertJsonPath('message', 'DNS management is available only for connected nameserver domains.');

        Http::assertNothingSent();
    }

    public function test_dns_records_can_be_edited_in_the_connected_zone(): void
    {
        config(['services.cloudflare.api_token' => 'platform-token']);
        Http::fake(function (ClientRequest $request) {
            if ($request->url() === 'https://api.cloudflare.com/client/v4/zones/zone-id') {
                return Http::response([
                    'success' => true,
                    'result' => ['id' => 'zone-id', 'name' => 'example.com', 'status' => 'active'],
                ]);
            }
            if ($request->method() === 'PUT') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        'id' => 'record-id',
                        'type' => 'A',
                        'name' => 'www.example.com',
                        'content' => '192.0.2.21',
                        'ttl' => 300,
                        'proxied' => false,
                    ],
                ]);
            }

            return Http::response([
                'success' => true,
                'result' => [[
                    'id' => 'record-id',
                    'type' => 'A',
                    'name' => 'www.example.com',
                    'content' => '192.0.2.20',
                    'ttl' => 1,
                    'proxied' => true,
                ]],
                'result_info' => ['total_pages' => 1],
            ]);
        });

        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'domain' => 'example.com',
            'admin_id' => $admin->id,
            'domain_connection_method' => 'NAMESERVER',
            'cloudflare_zone_id' => 'zone-id',
            'cloudflare_nameservers' => ['ns1.cloudflare.com', 'ns2.cloudflare.com'],
            'connection_status' => 'connected',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/websites/{$website->id}/dns/records/record-id", [
                'type' => 'A',
                'name' => 'www',
                'content' => '192.0.2.21',
                'ttl' => 300,
                'proxied' => false,
            ])
            ->assertOk()
            ->assertJsonPath('record.content', '192.0.2.21');

        Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'PUT'
            && $request->url() === 'https://api.cloudflare.com/client/v4/zones/zone-id/dns_records/record-id'
            && $request['content'] === '192.0.2.21');
    }

    public function test_srv_records_send_only_cloudflare_supported_data_fields(): void
    {
        config(['services.cloudflare.api_token' => 'platform-token']);
        Http::fake(function (ClientRequest $request) {
            if ($request->url() === 'https://api.cloudflare.com/client/v4/zones/zone-id') {
                return Http::response([
                    'success' => true,
                    'result' => ['id' => 'zone-id', 'name' => 'example.com', 'status' => 'active'],
                ]);
            }
            if ($request->method() === 'POST') {
                return Http::response([
                    'success' => true,
                    'result' => ['id' => 'srv-record-id', 'type' => 'SRV', 'name' => '_sip._tcp.example.com'],
                ], 201);
            }

            return Http::response([
                'success' => true,
                'result' => [],
                'result_info' => ['total_pages' => 1],
            ]);
        });

        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'domain' => 'example.com',
            'admin_id' => $admin->id,
            'domain_connection_method' => 'NAMESERVER',
            'cloudflare_zone_id' => 'zone-id',
            'cloudflare_nameservers' => ['ns1.cloudflare.com', 'ns2.cloudflare.com'],
            'connection_status' => 'connected',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/dns/records", [
                'type' => 'SRV',
                'name' => '_sip._tcp',
                'ttl' => 1,
                'data' => [
                    'service' => '_sip',
                    'proto' => '_tcp',
                    'priority' => 10,
                    'weight' => 5,
                    'port' => 5060,
                    'target' => 'sip.example.net',
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('record.id', 'srv-record-id');

        Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.cloudflare.com/client/v4/zones/zone-id/dns_records'
            && $request['name'] === '_sip._tcp.example.com'
            && $request['data'] === [
                'priority' => 10,
                'weight' => 5,
                'port' => 5060,
                'target' => 'sip.example.net',
            ]);
    }
}
