<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Models\Website;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WebsiteContentToolsTest extends TestCase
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

    public function test_sitemap_and_llms_txt_only_include_published_pages(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'domain' => 'example.com',
            'admin_id' => $admin->id,
            'description' => 'A useful website',
        ]);
        $website->pages()->create([
            'title' => 'Home',
            'slug' => 'home',
            'path' => '/',
            'status' => 'published',
            'meta_description' => 'Welcome home',
        ]);
        $website->pages()->create([
            'title' => 'Draft page',
            'slug' => 'draft-page',
            'path' => '/draft-page',
            'status' => 'draft',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/websites/{$website->id}/sitemap")
            ->assertOk()
            ->assertJsonPath('url', 'https://example.com/sitemap.xml')
            ->assertJsonPath('page_count', 1)
            ->assertJsonPath('content', fn (string $content): bool => str_contains($content, 'https://example.com/')
                && ! str_contains($content, 'draft-page'));

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/websites/{$website->id}/llms-txt")
            ->assertOk()
            ->assertJsonPath('url', 'https://example.com/llms.txt')
            ->assertJsonPath('page_count', 1)
            ->assertJsonPath('content', fn (string $content): bool => str_contains($content, '[Home](https://example.com/)')
                && ! str_contains($content, 'Draft page'));
    }

    public function test_public_sitemap_and_llms_txt_are_served_for_the_website_host(): void
    {
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'domain' => 'example.com',
            'status' => 'active',
        ]);
        $website->pages()->create([
            'title' => 'About',
            'slug' => 'about',
            'path' => '/about',
            'status' => 'published',
            'meta_description' => 'Our story',
        ]);

        $this->get('/api/public-websites/sitemap?host=example.com')
            ->assertOk()
            ->assertHeader('content-type', 'application/xml; charset=UTF-8')
            ->assertSee('<loc>https://example.com/about</loc>', false);

        $this->get('/api/public-websites/llms.txt?host=example.com')
            ->assertOk()
            ->assertHeader('content-type', 'text/plain; charset=UTF-8')
            ->assertSee('[About](https://example.com/about): Our story', false);

        $this->get('http://example.com/llms.txt')
            ->assertOk()
            ->assertHeader('content-type', 'text/plain; charset=UTF-8')
            ->assertSee('[About](https://example.com/about): Our story', false);

        $this->get('http://example.com/sitemap.xml')
            ->assertOk()
            ->assertHeader('content-type', 'application/xml; charset=UTF-8')
            ->assertSee('<url><loc>https://example.com/about</loc>', false)
            ->assertSee('</url></urlset>', false);
    }
}
