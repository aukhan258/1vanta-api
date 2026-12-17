<?php

namespace Tests\Feature\Api;

use App\Jobs\VerifyWebsiteDomains;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteDomain;
use App\Services\WebsiteDnsLookupService;
use App\Services\WebsiteDomainsService;
use App\Services\WebsiteTlsProbeService;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\TestCase;

class WebsiteDomainsTest extends TestCase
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

        // The legacy seed migration assumes website ID 1 already exists.
        $migrationPaths = array_values(array_filter(
            glob(database_path('migrations/*.php')) ?: [],
            static fn (string $path): bool => ! str_ends_with($path, '2026_12_04_000001_seed_iron_zone_website.php'),
        ));
        $this->artisan('migrate', [
            '--force' => true,
            '--path' => $migrationPaths,
            '--realpath' => true,
        ])->assertExitCode(0);
    }

    public function test_a_website_can_connect_multiple_domains_and_change_the_primary(): void
    {
        $this->mock(WebsiteDnsLookupService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('ipv4')->with('first.example')->twice()->andReturn([], ['192.0.2.10']);
            $mock->shouldReceive('ipv4')->with('www.first.example')->twice()->andReturn([], ['192.0.2.10']);
            $mock->shouldReceive('ipv4')->with('second.example')->twice()->andReturn([], ['192.0.2.10']);
            $mock->shouldReceive('ipv4')->with('www.second.example')->twice()->andReturn([], ['192.0.2.10']);
        });

        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://temporary.example.test/',
            'admin_id' => $admin->id,
        ]);

        $this->actingAs($admin, 'sanctum');

        $first = $this->postJson("/api/websites/{$website->id}/domains", [
            'domain' => 'WWW.First.Example',
        ])
            ->assertCreated()
            ->assertJsonPath('domain.domain', 'first.example')
            ->assertJsonPath('domain.connection_status', 'pending_activation');
        $firstId = $first->json('domain.id');

        $this->postJson("/api/websites/{$website->id}/domains/{$firstId}/verify")
            ->assertOk()
            ->assertJsonPath('domain.connection_status', 'active')
            ->assertJsonPath('domain.is_primary', true);

        $second = $this->postJson("/api/websites/{$website->id}/domains", [
            'domain' => 'second.example',
        ])
            ->assertCreated()
            ->assertJsonPath('domain.is_primary', false);
        $secondId = $second->json('domain.id');

        $this->postJson("/api/websites/{$website->id}/domains/{$secondId}/verify")
            ->assertOk()
            ->assertJsonPath('domain.connection_status', 'active')
            ->assertJsonPath('domain.is_primary', false);

        $this->patchJson("/api/websites/{$website->id}/domains/{$secondId}/primary")
            ->assertOk()
            ->assertJsonPath('domain.is_primary', true);

        $this->assertDatabaseHas('websites', [
            'id' => $website->id,
            'primary_domain' => 'second.example',
        ]);

        $this->getJson('/api/public-websites?host=first.example')
            ->assertOk()
            ->assertJsonPath('website.id', $website->id)
            ->assertJsonPath('website.domain', 'second.example');
        $this->getJson('/api/public-websites?host=www.second.example')
            ->assertOk()
            ->assertJsonPath('website.id', $website->id);
    }

    public function test_a_custom_domain_can_be_added_with_cloudflare_nameservers(): void
    {
        config(['services.cloudflare.api_token' => 'platform-token']);
        Http::fake(function (ClientRequest $request) {
            if ($request->method() === 'GET') {
                return Http::response(['success' => true, 'result' => []]);
            }

            return Http::response([
                'success' => true,
                'result' => [
                    'id' => 'zone-id',
                    'name' => 'customer.example',
                    'status' => 'pending',
                    'name_servers' => ['ns1.cloudflare.com', 'ns2.cloudflare.com'],
                ],
            ], 201);
        });

        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://temporary.example.test/',
            'admin_id' => $admin->id,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/domains", [
                'domain' => 'customer.example',
                'method' => 'NAMESERVER',
            ])
            ->assertCreated()
            ->assertJsonPath('domain.method', 'NAMESERVER')
            ->assertJsonPath('domain.nameservers.0', 'ns1.cloudflare.com')
            ->assertJsonPath('domain.connection_status', 'pending');

        $this->assertDatabaseHas('website_domains', [
            'website_id' => $website->id,
            'domain' => 'customer.example',
            'cloudflare_zone_id' => 'zone-id',
            'connection_status' => 'pending',
        ]);
        Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.cloudflare.com/client/v4/zones'
            && $request['name'] === 'customer.example'
            && $request['type'] === 'full');
    }

    public function test_background_check_activates_a_domain_after_nameserver_delegation(): void
    {
        config(['services.cloudflare.api_token' => 'platform-token']);
        $dnsRecords = [];
        Http::fake(function (ClientRequest $request) use (&$dnsRecords) {
            if ($request->url() === 'https://api.cloudflare.com/client/v4/zones/zone-id') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        'id' => 'zone-id',
                        'name' => 'customer.example',
                        'status' => 'active',
                    ],
                ]);
            }

            if ($request->method() === 'GET' && str_contains($request->url(), '/dns_records?')) {
                return Http::response([
                    'success' => true,
                    'result' => $dnsRecords,
                    'result_info' => ['total_pages' => 1],
                ]);
            }

            if ($request->method() === 'POST' && str_contains($request->url(), '/dns_records')) {
                $dnsRecords[] = [
                    'id' => 'record-'.$request['name'],
                    'type' => $request['type'],
                    'name' => $request['name'],
                    'content' => $request['content'],
                    'proxied' => $request['proxied'],
                    'ttl' => $request['ttl'],
                ];

                return Http::response([
                    'success' => true,
                    'result' => end($dnsRecords),
                ], 201);
            }

            return Http::response(['success' => true, 'result' => []]);
        });

        $this->mock(WebsiteDnsLookupService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('nameservers')
                ->with('customer.example')
                ->twice()
                ->andReturn(['ns1.cloudflare.com', 'ns2.cloudflare.com']);
            $mock->shouldReceive('ipv4')
                ->with('customer.example')
                ->once()
                ->andReturn(['104.16.0.1']);
            $mock->shouldReceive('ipv4')
                ->with('www.customer.example')
                ->once()
                ->andReturn(['104.16.0.1']);
        });
        $this->mock(WebsiteTlsProbeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('hasValidCertificate')
                ->with('customer.example', '104.16.0.1')
                ->once()
                ->andReturn(true);
            $mock->shouldReceive('hasValidCertificate')
                ->with('www.customer.example', '104.16.0.1')
                ->once()
                ->andReturn(true);
        });

        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://temporary.example.test/',
            'admin_id' => $admin->id,
        ]);
        $domain = WebsiteDomain::query()->create([
            'website_id' => $website->id,
            'domain' => 'customer.example',
            'method' => 'NAMESERVER',
            'dns_verification_status' => 'pending',
            'connection_status' => 'pending',
            'ssl_status' => 'not_started',
            'cloudflare_zone_id' => 'zone-id',
            'cloudflare_nameservers' => ['ns1.cloudflare.com', 'ns2.cloudflare.com'],
        ]);

        (new VerifyWebsiteDomains($website->id))->handle(app(WebsiteDomainsService::class));

        $this->assertDatabaseHas('website_domains', [
            'id' => $domain->id,
            'connection_status' => 'active',
            'dns_verification_status' => 'connected',
            'ssl_status' => 'ssl_active',
        ]);
        $this->assertDatabaseHas('websites', [
            'id' => $website->id,
            'primary_domain' => 'customer.example',
        ]);
        foreach (['customer.example', 'www.customer.example'] as $hostname) {
            Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'POST'
                && $request->url() === 'https://api.cloudflare.com/client/v4/zones/zone-id/dns_records'
                && $request['type'] === 'A'
                && $request['name'] === $hostname
                && $request['content'] === '192.0.2.10'
                && $request['proxied'] === true);
        }
    }

    public function test_pending_domains_do_not_resolve_and_domains_cannot_be_claimed_twice(): void
    {
        $this->mock(WebsiteDnsLookupService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('ipv4')->with('claimed.example')->once()->andReturn([]);
            $mock->shouldReceive('ipv4')->with('www.claimed.example')->once()->andReturn([]);
        });

        $admin = User::factory()->create(['role_id' => 2]);
        $firstWebsite = Website::query()->create([
            'name' => 'First site',
            'url' => 'https://first.example.test/',
            'admin_id' => $admin->id,
        ]);
        $secondWebsite = Website::query()->create([
            'name' => 'Second site',
            'url' => 'https://second.example.test/',
            'admin_id' => $admin->id,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$firstWebsite->id}/domains", ['domain' => 'claimed.example'])
            ->assertCreated();

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$secondWebsite->id}/domains", ['domain' => 'www.claimed.example'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('domain');

        $this->getJson('/api/public-websites?host=claimed.example')
            ->assertOk()
            ->assertJsonPath('website', null);
    }

    public function test_verified_custom_domain_is_rendered_by_laravel_web_route(): void
    {
        $website = Website::query()->create([
            'name' => 'Laravel rendered website',
            'url' => 'https://temporary.example.test/',
        ]);
        WebsiteDomain::query()->create([
            'website_id' => $website->id,
            'domain' => 'customer.example',
            'method' => 'A_RECORD',
            'dns_verification_status' => 'connected',
            'connection_status' => 'active',
            'ssl_status' => 'ssl_pending',
            'is_primary' => true,
        ]);
        $website->pages()->create([
            'title' => 'Laravel home page',
            'slug' => 'home',
            'path' => '/',
            'content' => 'Rendered by the Laravel public website route.',
            'status' => 'published',
        ]);

        $this->get('http://customer.example/')
            ->assertOk()
            ->assertSee('<title>Laravel home page</title>', false)
            ->assertSee('<h1>Laravel home page</h1>', false)
            ->assertSee('Rendered by the Laravel public website route.')
            ->assertSee('public-website-header', false);
    }

    public function test_version_three_builder_content_is_rendered_as_html_on_laravel_web_route(): void
    {
        $website = Website::query()->create([
            'name' => 'Builder website',
            'url' => 'https://temporary.example.test/',
        ]);
        WebsiteDomain::query()->create([
            'website_id' => $website->id,
            'domain' => 'builder.example',
            'method' => 'A_RECORD',
            'dns_verification_status' => 'connected',
            'connection_status' => 'active',
            'ssl_status' => 'ssl_pending',
            'is_primary' => true,
        ]);
        $website->pages()->create([
            'title' => 'Builder page',
            'slug' => 'home',
            'path' => '/',
            'content' => json_encode([
                'version' => 3,
                'showPageTitle' => false,
                'elements' => [[
                    'id' => 'root-container',
                    'type' => 'container',
                    'customClass' => 'website-page-hero',
                    'customCss' => 'background-color:#6a0606',
                    'children' => [[
                        'id' => 'hero-heading',
                        'type' => 'htmlElement',
                        'tag' => 'h1',
                        'body' => 'Rendered builder heading',
                        'customCss' => 'color:#123456;font-size:clamp(24px, 5vw, 48px);font-family:Verdana, sans-serif',
                        'mobileCss' => 'font-size:24px',
                        'hoverCss' => 'opacity:0.9',
                    ], [
                        'id' => 'hero-copy',
                        'type' => 'text',
                        'body' => "First paragraph.\n\nSecond paragraph.",
                        'tabletCss' => 'width:80%;position:fixed',
                    ]],
                ]],
            ], JSON_THROW_ON_ERROR),
            'status' => 'published',
        ]);

        $this->get('http://builder.example/')
            ->assertOk()
            ->assertSee('public-website-card-builder', false)
            ->assertSee('<h1', false)
            ->assertDontSee('<h1>Builder page</h1>', false)
            ->assertSee('Rendered builder heading')
            ->assertSee('First paragraph.')
            ->assertSee('Second paragraph.')
            ->assertSee('is-main-section website-page-hero', false)
            ->assertSee('gap:16px', false)
            ->assertSee('.website-public-builder-0-0:hover{opacity:0.9}', false)
            ->assertSee('@media (max-width: 900px) {.website-public-builder-0-1{width:80%!important}}', false)
            ->assertSee('@media (max-width: 600px) {.website-public-builder-0-0{font-size:24px!important}}', false)
            ->assertDontSee('position:fixed', false)
            ->assertSee('font-size:clamp(24px, 5vw, 48px)')
            ->assertDontSee('&quot;version&quot;', false);
    }

    public function test_background_domain_check_updates_ssl_for_each_connected_hostname(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://temporary.example.test/',
            'admin_id' => $admin->id,
        ]);
        $domain = WebsiteDomain::query()->create([
            'website_id' => $website->id,
            'domain' => 'example.com',
            'method' => 'A_RECORD',
            'dns_verification_status' => 'connected',
            'connection_status' => 'active',
            'ssl_status' => 'ssl_pending',
            'is_primary' => true,
        ]);

        $this->mock(WebsiteDnsLookupService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('ipv4')->with('example.com')->once()->andReturn(['192.0.2.10']);
            $mock->shouldReceive('ipv4')->with('www.example.com')->once()->andReturn(['192.0.2.10']);
        });
        $this->mock(WebsiteTlsProbeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('hasValidCertificate')->with('example.com', '192.0.2.10')->once()->andReturn(true);
            $mock->shouldReceive('hasValidCertificate')->with('www.example.com', '192.0.2.10')->once()->andReturn(true);
        });

        (new VerifyWebsiteDomains($website->id))->handle(app(WebsiteDomainsService::class));

        $this->assertDatabaseHas('website_domains', [
            'id' => $domain->id,
            'ssl_status' => 'ssl_active',
        ]);
    }
}
