<?php

namespace Tests\Feature\Api;

use App\Jobs\VerifyWebsiteDomains;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteDomain;
use App\Services\WebsiteDnsLookupService;
use App\Services\WebsiteDomainsService;
use App\Services\WebsiteTlsProbeService;
use Illuminate\Support\Facades\DB;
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
            ->assertSee('Rendered by the Laravel public website route.')
            ->assertSee('public-website-header', false);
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
