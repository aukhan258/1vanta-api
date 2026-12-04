<?php

namespace Tests\Feature\Api;

use App\Jobs\VerifyWebsiteDomain;
use App\Models\User;
use App\Models\Website;
use App\Services\WebsiteDnsLookupService;
use App\Services\WebsiteDomainService;
use App\Services\WebsiteTlsProbeService;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\TestCase;

class WebsiteDomainTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.driver' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'services.website.server_ip' => '192.0.2.10',
        ]);
        DB::purge('sqlite');

        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
    }

    public function test_a_record_mode_verifies_both_hosts_without_calling_cloudflare(): void
    {
        Http::fake();
        $this->mock(WebsiteDnsLookupService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('ipv4')->with('example.com')->times(3)->andReturn(['192.0.2.10']);
            $mock->shouldReceive('ipv4')->with('www.example.com')->times(3)->andReturn(['192.0.2.10']);
        });

        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://temporary.example.test/',
            'admin_id' => $admin->id,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/domain/validate", [
                'domain' => 'www.example.com',
            ])
            ->assertOk()
            ->assertJsonPath('valid', true)
            ->assertJsonPath('server_ip', '192.0.2.10');

        $this->assertDatabaseHas('websites', [
            'id' => $website->id,
            'domain' => null,
            'pending_domain' => null,
            'validated_domain' => 'example.com',
            'connection_status' => 'validation_successful',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/domain/connect", [
                'domain' => 'www.example.com',
                'method' => 'A_RECORD',
            ])
            ->assertCreated()
            ->assertJsonPath('connection.pending_domain', 'example.com')
            ->assertJsonPath('connection.server_ip', '192.0.2.10')
            ->assertJsonPath('connection.connection_status', 'pending_activation')
            ->assertJsonPath('connection.dns_verification_status', 'validation_successful');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/domain/verify")
            ->assertOk()
            ->assertJsonPath('connection.domain', 'example.com')
            ->assertJsonPath('connection.method', 'A_RECORD')
            ->assertJsonPath('connection.connection_status', 'active')
            ->assertJsonPath('connection.ssl_status', 'ssl_pending');

        $this->assertDatabaseHas('websites', [
            'id' => $website->id,
            'domain' => 'example.com',
            'pending_domain' => null,
            'connection_status' => 'active',
        ]);
        Http::assertNothingSent();
    }

    public function test_a_record_domain_can_be_added_before_dns_propagates(): void
    {
        Http::fake();
        $this->mock(WebsiteDnsLookupService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('ipv4')->with('example.com')->twice()->andReturn([]);
            $mock->shouldReceive('ipv4')->with('www.example.com')->twice()->andReturn(['192.0.2.10']);
        });

        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://temporary.example.test/',
            'admin_id' => $admin->id,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/domain/validate", [
                'domain' => 'example.com',
            ])
            ->assertOk()
            ->assertJsonPath('valid', false);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/domain/connect", [
                'domain' => 'example.com',
                'method' => 'A_RECORD',
            ])
            ->assertCreated()
            ->assertJsonPath('connection.pending_domain', 'example.com')
            ->assertJsonPath('connection.connection_status', 'pending_activation')
            ->assertJsonPath('connection.dns_verification_status', 'validation_required')
            ->assertJsonPath('message', 'Domain added. DNS is not pointing to the server yet; it will activate automatically once both A records match.');

        $this->assertDatabaseHas('websites', [
            'id' => $website->id,
            'domain' => null,
            'pending_domain' => 'example.com',
            'validated_domain' => null,
            'connection_status' => 'pending_activation',
        ]);

        Http::assertNothingSent();
    }

    public function test_a_record_domain_can_be_added_without_running_validation_first(): void
    {
        Http::fake();
        $this->mock(WebsiteDnsLookupService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('ipv4')->with('example.com')->once()->andReturn([]);
            $mock->shouldReceive('ipv4')->with('www.example.com')->once()->andReturn([]);
        });

        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://temporary.example.test/',
            'admin_id' => $admin->id,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/domain/connect", [
                'domain' => 'example.com',
                'method' => 'A_RECORD',
            ])
            ->assertCreated()
            ->assertJsonPath('connection.pending_domain', 'example.com')
            ->assertJsonPath('connection.connection_status', 'pending_activation')
            ->assertJsonPath('connection.dns_verification_status', 'validation_required');

        $this->assertDatabaseHas('websites', [
            'id' => $website->id,
            'pending_domain' => 'example.com',
            'validated_domain' => null,
            'connection_status' => 'pending_activation',
        ]);
    }

    public function test_validation_rejects_a_domain_already_assigned_to_another_website(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Website one',
            'url' => 'https://one.example.test/',
            'admin_id' => $admin->id,
            'domain' => 'example.com',
        ]);
        $otherWebsite = Website::query()->create([
            'name' => 'Website two',
            'url' => 'https://two.example.test/',
            'admin_id' => $admin->id,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$otherWebsite->id}/domain/validate", [
                'domain' => 'www.example.com',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('domain');
    }

    public function test_background_verification_activates_a_domain_and_updates_ssl_status(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://temporary.example.test/',
            'admin_id' => $admin->id,
            'pending_domain' => 'example.com',
            'domain_connection_method' => 'A_RECORD',
            'dns_verification_status' => 'validation_successful',
            'connection_status' => 'pending_activation',
            'ssl_status' => 'ssl_pending',
        ]);
        $this->mock(WebsiteDnsLookupService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('ipv4')->with('example.com')->twice()->andReturn(['192.0.2.10']);
            $mock->shouldReceive('ipv4')->with('www.example.com')->twice()->andReturn(['192.0.2.10']);
        });
        $this->mock(WebsiteTlsProbeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('hasValidCertificate')->with('example.com', '192.0.2.10')->once()->andReturn(true);
            $mock->shouldReceive('hasValidCertificate')->with('www.example.com', '192.0.2.10')->once()->andReturn(true);
        });

        (new VerifyWebsiteDomain($website->id))->handle(app(WebsiteDomainService::class));

        $this->assertDatabaseHas('websites', [
            'id' => $website->id,
            'domain' => 'example.com',
            'pending_domain' => null,
            'connection_status' => 'active',
            'dns_verification_status' => 'validation_successful',
            'ssl_status' => 'ssl_active',
        ]);
    }

    public function test_background_verification_keeps_pending_activation_during_dns_propagation(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://temporary.example.test/',
            'admin_id' => $admin->id,
            'pending_domain' => 'example.com',
            'domain_connection_method' => 'A_RECORD',
            'dns_verification_status' => 'validation_successful',
            'connection_status' => 'pending_activation',
            'ssl_status' => 'ssl_pending',
        ]);
        $this->mock(WebsiteDnsLookupService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('ipv4')->with('example.com')->once()->andReturn([]);
            $mock->shouldReceive('ipv4')->with('www.example.com')->once()->andReturn(['192.0.2.10']);
        });
        $this->mock(WebsiteTlsProbeService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('hasValidCertificate');
        });

        (new VerifyWebsiteDomain($website->id))->handle(app(WebsiteDomainService::class));

        $this->assertDatabaseHas('websites', [
            'id' => $website->id,
            'domain' => null,
            'pending_domain' => 'example.com',
            'connection_status' => 'pending_activation',
            'ssl_status' => 'ssl_pending',
        ]);
    }

    public function test_production_domain_information_never_returns_a_local_server_ip(): void
    {
        config([
            'app.env' => 'production',
            'app.url' => 'https://localhost',
            'services.website.server_ip' => '127.0.0.1',
            'services.website.public_host' => 'localhost',
        ]);
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://temporary.example.test/',
            'admin_id' => $admin->id,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/websites/{$website->id}/domain")
            ->assertOk()
            ->assertJsonPath('connection.server_ip', null);
    }

    public function test_production_requires_the_explicit_server_ip_instead_of_resolving_a_dns_host(): void
    {
        config([
            'app.env' => 'production',
            'app.url' => 'https://api.example.test',
            'services.website.server_ip' => null,
            'services.website.public_host' => '1.1.1.1',
        ]);
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://temporary.example.test/',
            'admin_id' => $admin->id,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/websites/{$website->id}/domain")
            ->assertOk()
            ->assertJsonPath('connection.server_ip', null);
    }

    public function test_nameserver_mode_requires_real_delegation_and_an_active_zone(): void
    {
        config(['services.cloudflare.api_token' => 'platform-token']);
        Http::fake(function (ClientRequest $request) {
            if ($request->method() === 'POST' && $request->url() === 'https://api.cloudflare.com/client/v4/zones') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        'id' => 'zone-id',
                        'name' => 'example.com',
                        'status' => 'pending',
                        'name_servers' => ['ns1.cloudflare.com', 'ns2.cloudflare.com'],
                    ],
                ], 201);
            }

            if ($request->url() === 'https://api.cloudflare.com/client/v4/zones/zone-id') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        'id' => 'zone-id',
                        'name' => 'example.com',
                        'status' => 'active',
                        'name_servers' => ['ns1.cloudflare.com', 'ns2.cloudflare.com'],
                    ],
                ]);
            }

            if (
                $request->method() === 'GET'
                && $request->url() === 'https://api.cloudflare.com/client/v4/zones/zone-id/dns_records?per_page=100&page=1'
            ) {
                return Http::response([
                    'success' => true,
                    'result' => [],
                    'result_info' => ['total_pages' => 1],
                ]);
            }

            if (
                $request->method() === 'POST'
                && $request->url() === 'https://api.cloudflare.com/client/v4/zones/zone-id/dns_records'
            ) {
                return Http::response([
                    'success' => true,
                    'result' => [
                        'id' => 'record-'.$request['name'],
                        'type' => $request['type'],
                        'name' => $request['name'],
                        'content' => $request['content'],
                    ],
                ], 201);
            }

            return Http::response(['success' => true, 'result' => []]);
        });
        $this->mock(WebsiteDnsLookupService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('nameservers')
                ->with('example.com')
                ->once()
                ->andReturn(['ns1.cloudflare.com', 'ns2.cloudflare.com']);
        });

        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://temporary.example.test/',
            'admin_id' => $admin->id,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/domain/connect", [
                'domain' => 'example.com',
                'method' => 'NAMESERVER',
            ])
            ->assertCreated()
            ->assertJsonPath('connection.nameservers.0', 'ns1.cloudflare.com')
            ->assertJsonPath('connection.connection_status', 'pending');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/domain/verify")
            ->assertOk()
            ->assertJsonPath('connection.connection_status', 'connected')
            ->assertJsonPath('connection.method', 'NAMESERVER')
            ->assertJsonPath('connection.domain', 'example.com');

        Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.cloudflare.com/client/v4/zones');
        foreach (['example.com', 'www.example.com'] as $hostname) {
            Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'POST'
                && $request->url() === 'https://api.cloudflare.com/client/v4/zones/zone-id/dns_records'
                && $request['type'] === 'A'
                && $request['name'] === $hostname
                && $request['content'] === '192.0.2.10'
                && $request['proxied'] === false);
        }
        $this->assertDatabaseHas('websites', [
            'id' => $website->id,
            'domain' => 'example.com',
            'pending_domain' => null,
            'connection_status' => 'connected',
        ]);
    }

    public function test_nameserver_mode_waits_for_the_assigned_nameservers(): void
    {
        config(['services.cloudflare.api_token' => 'platform-token']);
        Http::fake(function (ClientRequest $request) {
            if ($request->method() === 'POST') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        'id' => 'zone-id',
                        'name' => 'example.com',
                        'status' => 'pending',
                        'name_servers' => ['ns1.cloudflare.com', 'ns2.cloudflare.com'],
                    ],
                ], 201);
            }

            if ($request->url() === 'https://api.cloudflare.com/client/v4/zones/zone-id') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        'id' => 'zone-id',
                        'name' => 'example.com',
                        'status' => 'active',
                        'name_servers' => ['ns1.cloudflare.com', 'ns2.cloudflare.com'],
                    ],
                ]);
            }

            return Http::response(['success' => true, 'result' => []]);
        });
        $this->mock(WebsiteDnsLookupService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('nameservers')
                ->with('example.com')
                ->once()
                ->andReturn(['ns1.other-provider.com', 'ns2.other-provider.com']);
        });

        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://temporary.example.test/',
            'admin_id' => $admin->id,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/domain/connect", [
                'domain' => 'example.com',
                'method' => 'NAMESERVER',
            ])
            ->assertCreated();

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/domain/verify")
            ->assertOk()
            ->assertJsonPath('connection.connection_status', 'pending')
            ->assertJsonPath('connection.domain', null);
    }

    public function test_nameserver_mode_does_not_connect_when_cloudflare_has_a_conflicting_record(): void
    {
        config(['services.cloudflare.api_token' => 'platform-token']);
        Http::fake(function (ClientRequest $request) {
            if ($request->method() === 'POST' && $request->url() === 'https://api.cloudflare.com/client/v4/zones') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        'id' => 'zone-id',
                        'name' => 'example.com',
                        'status' => 'pending',
                        'name_servers' => ['ns1.cloudflare.com', 'ns2.cloudflare.com'],
                    ],
                ], 201);
            }

            if ($request->url() === 'https://api.cloudflare.com/client/v4/zones/zone-id') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        'id' => 'zone-id',
                        'name' => 'example.com',
                        'status' => 'active',
                        'name_servers' => ['ns1.cloudflare.com', 'ns2.cloudflare.com'],
                    ],
                ]);
            }

            if (
                $request->method() === 'GET'
                && $request->url() === 'https://api.cloudflare.com/client/v4/zones/zone-id/dns_records?per_page=100&page=1'
            ) {
                return Http::response([
                    'success' => true,
                    'result' => [[
                        'id' => 'www-cname',
                        'type' => 'CNAME',
                        'name' => 'www.example.com',
                        'content' => 'legacy.example.net',
                    ]],
                    'result_info' => ['total_pages' => 1],
                ]);
            }

            return Http::response(['success' => true, 'result' => []]);
        });
        $this->mock(WebsiteDnsLookupService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('nameservers')
                ->with('example.com')
                ->once()
                ->andReturn(['ns1.cloudflare.com', 'ns2.cloudflare.com']);
        });

        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://temporary.example.test/',
            'admin_id' => $admin->id,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/domain/connect", [
                'domain' => 'example.com',
                'method' => 'NAMESERVER',
            ])
            ->assertCreated();

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/domain/verify")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Cloudflare already has a CNAME record for www.example.com. Resolve the conflict and retry.');

        $this->assertDatabaseHas('websites', [
            'id' => $website->id,
            'domain' => null,
            'pending_domain' => 'example.com',
            'connection_status' => 'failed',
        ]);
        Http::assertNotSent(fn (ClientRequest $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.cloudflare.com/client/v4/zones/zone-id/dns_records');
    }

    public function test_domain_connection_is_scoped_to_the_website_owner(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $otherAdmin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://temporary.example.test/',
            'admin_id' => $admin->id,
        ]);

        $this->actingAs($otherAdmin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/domain/connect", [
                'domain' => 'example.com',
                'method' => 'A_RECORD',
            ])
            ->assertForbidden();
    }
}
