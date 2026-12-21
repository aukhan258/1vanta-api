<?php

namespace Tests\Feature\Api;

use App\Models\FooterTemplate;
use App\Models\HeaderTemplate;
use App\Models\ThemePreset;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsitePage;
use App\Models\WebsiteTeamMember;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WebsiteControllerTest extends TestCase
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

    public function test_authenticated_users_can_list_websites(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/websites')
            ->assertOk()
            ->assertJsonPath('websites', []);
    }

    public function test_temporary_website_can_be_resolved_without_authentication(): void
    {
        Website::query()->create([
            'name' => 'Example site',
            'url' => 'http://1vato-example-site-1234.localhost:3000',
        ]);

        $this->getJson('/api/public-websites?host=1vato-example-site-1234.localhost')
            ->assertOk()
            ->assertJsonPath('website.name', 'Example site')
            ->assertJsonPath('website.url', 'http://1vato-example-site-1234.localhost:3000');
    }

    public function test_website_is_served_from_its_vps_preview_path(): void
    {
        $website = Website::query()->create([
            'name' => 'Preview site',
            'url' => 'http://189.31.82.139/preview/1',
            'status' => 'active',
        ]);

        $this->get('/preview/'.$website->id)
            ->assertOk()
            ->assertSee('Preview site')
            ->assertSee('href="/preview/'.$website->id.'/"', false);
    }

    public function test_website_is_served_from_its_temporary_preview_hostname(): void
    {
        config(['services.website.preview_host' => 'app.globalstudygrants.com']);
        $website = Website::query()->create([
            'name' => 'Preview site',
            'url' => 'http://preview-site-1.app.globalstudygrants.com',
            'status' => 'active',
        ]);
        $website->pages()->create([
            'title' => 'About Us',
            'slug' => 'about',
            'path' => '/about',
            'content' => 'About this preview site.',
            'status' => 'published',
            'sort_order' => 1,
        ]);

        $this->get('http://preview-site-'.$website->id.'.app.globalstudygrants.com/about')
            ->assertOk()
            ->assertSee('About Us')
            ->assertSee('href="/about"', false);

        $this->getJson('/api/public-websites?host=preview-site-'.$website->id.'.app.globalstudygrants.com&path=%2Fabout')
            ->assertOk()
            ->assertJsonPath('website.name', 'Preview site')
            ->assertJsonPath('page.title', 'About Us');
    }

    public function test_custom_domain_resolves_for_both_root_and_www_hosts(): void
    {
        Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://temporary.example.test/',
            'domain' => 'example.com',
        ]);

        $this->getJson('/api/public-websites?host=example.com')
            ->assertOk()
            ->assertJsonPath('website.name', 'Example site');

        $this->getJson('/api/public-websites?host=www.example.com')
            ->assertOk()
            ->assertJsonPath('website.name', 'Example site');
    }

    public function test_unknown_public_website_host_returns_no_site(): void
    {
        $this->getJson('/api/public-websites?host=unknown.example.test')
            ->assertOk()
            ->assertJsonPath('website', null);
    }

    public function test_team_member_can_add_and_edit_a_website_page(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $member = User::factory()->create(['role_id' => 3]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'admin_id' => $admin->id,
        ]);

        // Assign the team member to the website
        WebsiteTeamMember::query()->create([
            'website_id' => $website->id,
            'user_id' => $member->id,
            'role' => 'member',
            'permissions' => ['pages:edit'],
        ]);

        $response = $this->actingAs($member, 'sanctum')
            ->postJson("/api/websites/{$website->id}/pages", [
                'title' => 'About us',
                'slug' => 'about-us',
                'content' => 'A short introduction.',
            ])
            ->assertCreated()
            ->assertJsonPath('page.title', 'About us')
            ->assertJsonPath('page.slug', 'about-us');

        $pageId = $response->json('page.id');
        $this->putJson("/api/websites/{$website->id}/pages/{$pageId}", [
            'title' => 'Our story',
            'slug' => 'our-story',
            'content' => 'An updated introduction.',
        ])
            ->assertOk()
            ->assertJsonPath('page.title', 'Our story')
            ->assertJsonPath('page.content', 'An updated introduction.');

        $this->getJson("/api/websites/{$website->id}/pages")
            ->assertOk()
            ->assertJsonCount(1, 'pages')
            ->assertJsonPath('pages.0.slug', 'our-story');

        $this->assertDatabaseHas('website_pages', [
            'id' => $pageId,
            'website_id' => $website->id,
            'slug' => 'our-story',
        ]);
    }

    public function test_page_slugs_are_unique_per_website(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'admin_id' => $admin->id,
        ]);
        WebsitePage::query()->create([
            'website_id' => $website->id,
            'title' => 'About',
            'slug' => 'about',
            'content' => null,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/pages", [
                'title' => 'Another about',
                'slug' => 'about',
            ])
            ->assertUnprocessable()
            ->assertInvalid('slug');
    }

    public function test_admin_can_create_a_website(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/websites', [
                'name' => 'Example site',
                'url' => 'https://example.com/',
            ])
            ->assertCreated()
            ->assertJsonPath('website.name', 'Example site')
            ->assertJsonPath('website.url', 'https://example.com/');

        $this->assertDatabaseHas('websites', [
            'name' => 'Example site',
            'url' => 'https://example.com/',
        ]);
    }

    public function test_local_temporary_websites_use_the_laravel_preview_route(): void
    {
        config(['services.website.preview_host' => 'app.globalstudygrants.com']);
        $admin = User::factory()->create(['role_id' => 2]);

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/websites', [
                'name' => 'Local preview site',
                'url' => 'http://1vanto-local-preview-1234.localhost:3000',
            ])
            ->assertCreated();

        $websiteId = $response->json('website.id');
        $previewUrl = 'http://local-preview-site-'.$websiteId.'.app.globalstudygrants.com';

        $response->assertJsonPath('website.url', $previewUrl);
        $this->assertDatabaseHas('websites', [
            'id' => $websiteId,
            'url' => $previewUrl,
        ]);
        $this->get('/preview/'.$websiteId)
            ->assertOk()
            ->assertSee('Local preview site');

        $existingWebsite = Website::query()->create([
            'name' => 'Existing local preview site',
            'url' => 'http://1vanto-existing-1234.localhost:3000',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/websites')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $existingWebsite->id,
                'url' => 'http://existing-local-preview-site-'.$existingWebsite->id.'.app.globalstudygrants.com',
            ]);
    }

    public function test_new_website_uses_system_owner_default_theme_and_layout(): void
    {
        $theme = ThemePreset::query()->create([
            'name' => 'Default theme',
            'configuration' => ['primaryColor' => '#2468ac'],
            'is_active' => true,
            'is_default' => true,
        ]);
        $header = HeaderTemplate::query()->create([
            'name' => 'Default header',
            'configuration' => ['layout' => 'logo-left'],
            'is_active' => true,
            'is_default' => true,
        ]);
        $footer = FooterTemplate::query()->create([
            'name' => 'Default footer',
            'configuration' => ['layout' => 'simple'],
            'is_active' => true,
            'is_default' => true,
        ]);
        $admin = User::factory()->create(['role_id' => 2]);

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/websites', [
                'name' => 'Example site',
                'url' => 'https://example.com/',
                'domain' => 'example.com',
            ])
            ->assertCreated()
            ->assertJsonPath('website.settings.design.theme_preset_id', $theme->id)
            ->assertJsonPath('website.settings.design.header_template_id', $header->id)
            ->assertJsonPath('website.settings.design.footer_template_id', $footer->id);

        $this->getJson('/api/public-websites?host=example.com')
            ->assertOk()
            ->assertJsonPath('website.design.primary_color', '#2468ac')
            ->assertJsonPath('website.design.theme.configuration.primaryColor', '#2468ac')
            ->assertJsonPath('layout.header.id', $header->id)
            ->assertJsonPath('layout.footer.id', $footer->id);
    }

    public function test_assigned_member_can_choose_templates_and_change_website_color(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $member = User::factory()->create(['role_id' => 3]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'domain' => 'example.com',
            'admin_id' => $admin->id,
        ]);
        $homePage = $website->pages()->create([
            'title' => 'Home',
            'slug' => 'home',
            'path' => '/',
            'status' => 'published',
            'sort_order' => 0,
        ]);
        $aboutPage = $website->pages()->create([
            'title' => 'About us',
            'slug' => 'about',
            'path' => '/about',
            'status' => 'published',
            'sort_order' => 1,
        ]);
        $website->pages()->create([
            'title' => 'Draft page',
            'slug' => 'draft-page',
            'path' => '/draft-page',
            'status' => 'draft',
            'sort_order' => 2,
        ]);
        $theme = ThemePreset::query()->create([
            'name' => 'Member selected theme',
            'configuration' => ['primaryColor' => '#157e70'],
            'is_active' => true,
        ]);
        $header = HeaderTemplate::query()->create([
            'name' => 'Member selected header',
            'configuration' => ['layout' => 'centered'],
            'is_active' => true,
        ]);
        $footer = FooterTemplate::query()->create([
            'name' => 'Member selected footer',
            'configuration' => ['layout' => 'columns'],
            'is_active' => true,
        ]);
        WebsiteTeamMember::query()->create([
            'website_id' => $website->id,
            'user_id' => $member->id,
            'role' => 'member',
            'permissions' => [],
        ]);

        $this->actingAs($member, 'sanctum')
            ->getJson("/api/websites/{$website->id}/design")
            ->assertOk()
            ->assertJsonCount(1, 'options.themes')
            ->assertJsonCount(1, 'options.headers')
            ->assertJsonCount(1, 'options.footers')
            ->assertJsonCount(2, 'design.header_menu')
            ->assertJsonCount(9, 'design.single_post_template.sections')
            ->assertJsonPath('design.header_menu.0.label', 'Home')
            ->assertJsonPath('design.header_menu.1.label', 'About us');

        $this->patchJson("/api/websites/{$website->id}/design", [
            'theme_preset_id' => $theme->id,
            'header_template_id' => $header->id,
            'footer_template_id' => $footer->id,
            'header_overrides' => [
                'backgroundColor' => '#f0f0f0',
                'textColor' => '#202020',
                'linkColor' => '#334455',
                'buttonColor' => '#556677',
                'buttonTextColor' => '#ffffff',
                'logoUrl' => 'https://example.com/logo.png',
                'showLogo' => true,
                'logoWidth' => 180,
                'logoHeight' => 54,
                'logoMargin' => ['top' => 2, 'right' => 4, 'bottom' => 6, 'left' => 8],
                'logoPadding' => ['top' => 1, 'right' => 3, 'bottom' => 5, 'left' => 7],
            ],
            'header_menu' => [
                ['page_id' => $aboutPage->id, 'label' => 'Our story'],
                ['page_id' => $homePage->id, 'label' => 'Welcome'],
            ],
            'color_overrides' => [
                'primaryColor' => '#ab34cd',
                'linkColor' => '#123abc',
                'buttonColor' => '#5a29c7',
            ],
            'footer_overrides' => [
                'backgroundColor' => '#223344',
                'textColor' => '#fefefe',
                'linkColor' => '#bbccdd',
                'logoSection' => true,
                'showLogo' => true,
                'logoUrl' => 'https://example.com/footer-logo.png',
                'logoWidth' => 160,
                'logoHeight' => 48,
                'logoMargin' => ['top' => 1, 'right' => 2, 'bottom' => 3, 'left' => 4],
                'logoPadding' => ['top' => 2, 'right' => 3, 'bottom' => 4, 'left' => 5],
                'description' => 'A website for good things.',
                'contactEmail' => 'hello@example.com',
                'contactWhatsApp' => '+1 555 0101',
                'contactPhone' => '+1 555 0100',
                'contactAddress' => '1 Example Street',
                'socialSection' => true,
                'socialLinks' => ['instagram' => 'https://instagram.com/example'],
                'copyrightTemplate' => '© {CURRENT_YEAR} {WEBSITE_NAME}',
                'showPoweredBy' => false,
            ],
            'footer_menu' => [
                ['page_id' => $homePage->id, 'label' => 'Start here'],
                ['page_id' => $aboutPage->id, 'label' => 'Our story'],
            ],
            'single_post_template' => [
                'sections' => ['title', 'content', 'comment_form', 'back_link'],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('design.primary_color', '#ab34cd')
            ->assertJsonPath('design.theme.configuration.primaryColor', '#ab34cd')
            ->assertJsonPath('design.theme.configuration.linkColor', '#123abc')
            ->assertJsonPath('design.theme.configuration.buttonColor', '#5a29c7')
            ->assertJsonPath('design.header_overrides.linkColor', '#334455')
            ->assertJsonPath('design.header.configuration.backgroundColor', '#f0f0f0')
            ->assertJsonPath('design.header.configuration.logoWidth', 180)
            ->assertJsonPath('design.header.configuration.logoMargin.left', 8)
            ->assertJsonPath('design.header.configuration.logoPadding.bottom', 5)
            ->assertJsonPath('design.header_menu.0.label', 'Our story')
            ->assertJsonPath('design.header_menu.0.path', '/about')
            ->assertJsonPath('design.footer_overrides.backgroundColor', '#223344')
            ->assertJsonPath('design.footer.configuration.backgroundColor', '#223344')
            ->assertJsonPath('design.footer.configuration.textColor', '#fefefe')
            ->assertJsonPath('design.footer.configuration.linkColor', '#bbccdd')
            ->assertJsonPath('design.footer.configuration.logoUrl', 'https://example.com/footer-logo.png')
            ->assertJsonPath('design.footer.configuration.logoWidth', 160)
            ->assertJsonPath('design.footer.configuration.logoMargin.left', 4)
            ->assertJsonPath('design.footer.configuration.description', 'A website for good things.')
            ->assertJsonPath('design.footer.configuration.contactEmail', 'hello@example.com')
            ->assertJsonPath('design.footer.configuration.contactWhatsApp', '+1 555 0101')
            ->assertJsonPath('design.footer.configuration.socialLinks.instagram', 'https://instagram.com/example')
            ->assertJsonPath('design.footer.configuration.showPoweredBy', false)
            ->assertJsonPath('design.footer_menu.0.label', 'Start here')
            ->assertJsonPath('design.footer_menu.0.path', '/')
            ->assertJsonPath('design.footer_menu.1.label', 'Our story')
            ->assertJsonPath('design.footer_menu.1.path', '/about')
            ->assertJsonPath('design.single_post_template.sections.0', 'title')
            ->assertJsonPath('design.single_post_template.sections.1', 'content')
            ->assertJsonCount(4, 'design.single_post_template.sections');

        $this->getJson('/api/public-websites?host=example.com')
            ->assertOk()
            ->assertJsonPath('website.design.theme_preset_id', $theme->id)
            ->assertJsonPath('website.design.primary_color', '#ab34cd')
            ->assertJsonPath('website.design.header_menu.0.label', 'Our story')
            ->assertJsonPath('website.design.header_menu.0.path', '/about')
            ->assertJsonPath('website.design.footer_menu.0.label', 'Start here')
            ->assertJsonPath('website.design.footer_menu.0.path', '/')
            ->assertJsonPath('website.design.single_post_template.sections.2', 'comment_form')
            ->assertJsonPath('layout.header.id', $header->id)
            ->assertJsonPath('layout.header.configuration.linkColor', '#334455')
            ->assertJsonPath('layout.header.configuration.logoUrl', 'https://example.com/logo.png')
            ->assertJsonPath('layout.header.configuration.logoHeight', 54)
            ->assertJsonPath('layout.footer.id', $footer->id)
            ->assertJsonPath('layout.footer.configuration.backgroundColor', '#223344')
            ->assertJsonPath('layout.footer.configuration.logoUrl', 'https://example.com/footer-logo.png')
            ->assertJsonPath('layout.footer.configuration.linkColor', '#bbccdd');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/websites/{$website->id}/design", [
                'primary_color' => '#3388aa',
            ])
            ->assertOk()
            ->assertJsonPath('design.primary_color', '#3388aa');

        $this->assertSame('#3388aa', $website->fresh()->settings['design']['primary_color']);
        $this->assertSame(
            '#123abc',
            $website->fresh()->settings['design']['color_overrides']['linkColor'],
        );
    }

    public function test_member_cannot_change_an_unassigned_website_design_and_invalid_design_is_rejected(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $otherAdmin = User::factory()->create(['role_id' => 2]);
        $member = User::factory()->create(['role_id' => 3]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'admin_id' => $admin->id,
        ]);
        $otherWebsite = Website::query()->create([
            'name' => 'Other site',
            'url' => 'https://other.example/',
            'admin_id' => $otherAdmin->id,
        ]);
        $otherPage = $otherWebsite->pages()->create([
            'title' => 'Other page',
            'slug' => 'other',
            'path' => '/other',
            'status' => 'published',
        ]);
        WebsiteTeamMember::query()->create([
            'website_id' => $otherWebsite->id,
            'user_id' => $member->id,
            'role' => 'member',
        ]);

        $this->actingAs($member, 'sanctum')
            ->patchJson("/api/websites/{$website->id}/design", ['primary_color' => '#bad'])
            ->assertForbidden();

        WebsiteTeamMember::query()->create([
            'website_id' => $website->id,
            'user_id' => $member->id,
            'role' => 'member',
        ]);

        $inactiveTheme = ThemePreset::query()->create([
            'name' => 'Inactive theme',
            'configuration' => ['primaryColor' => '#157e70'],
            'is_active' => false,
        ]);

        $this->patchJson("/api/websites/{$website->id}/design", [
            'primary_color' => 'red',
            'theme_preset_id' => $inactiveTheme->id,
        ])
            ->assertUnprocessable()
            ->assertInvalid(['primary_color', 'theme_preset_id']);

        $this->patchJson("/api/websites/{$website->id}/design", [
            'header_menu' => [
                ['page_id' => $otherPage->id, 'label' => 'Cross-website page'],
            ],
        ])
            ->assertUnprocessable()
            ->assertInvalid(['header_menu.0.page_id']);

        $draftPage = $website->pages()->create([
            'title' => 'Draft page',
            'slug' => 'draft-page',
            'path' => '/draft-page',
            'status' => 'draft',
        ]);
        $this->patchJson("/api/websites/{$website->id}/design", [
            'header_menu' => [
                ['page_id' => $draftPage->id, 'label' => 'Draft page'],
            ],
        ])
            ->assertUnprocessable()
            ->assertInvalid(['header_menu.0.page_id']);

        $this->patchJson("/api/websites/{$website->id}/design", [
            'header_overrides' => ['logoWidth' => 513],
        ])
            ->assertUnprocessable()
            ->assertInvalid(['header_overrides.logoWidth']);

        $this->patchJson("/api/websites/{$website->id}/design", [
            'footer_overrides' => ['backgroundColor' => 'red'],
        ])
            ->assertUnprocessable()
            ->assertInvalid(['footer_overrides.backgroundColor']);

        $this->patchJson("/api/websites/{$website->id}/design", [
            'footer_menu' => [
                ['page_id' => $otherPage->id, 'label' => 'Cross-website page'],
            ],
        ])
            ->assertUnprocessable()
            ->assertInvalid(['footer_menu.0.page_id']);

        $this->patchJson("/api/websites/{$website->id}/design", [
            'footer_overrides' => ['logoWidth' => 513],
        ])
            ->assertUnprocessable()
            ->assertInvalid(['footer_overrides.logoWidth']);

        $this->patchJson("/api/websites/{$website->id}/design", [
            'footer_overrides' => [
                'socialLinks' => ['instagram' => 'javascript:alert(1)'],
            ],
        ])
            ->assertUnprocessable()
            ->assertInvalid(['footer_overrides.socialLinks.instagram']);

        $this->patchJson("/api/websites/{$website->id}/design", [
            'single_post_template' => [
                'sections' => ['metadata', 'excerpt'],
            ],
        ])
            ->assertUnprocessable()
            ->assertInvalid(['single_post_template.sections']);

        $this->assertNull($website->fresh()->settings['design']['primary_color'] ?? null);
    }

    public function test_website_creation_seeds_category_pages_and_exposes_a_ten_minute_status(): void
    {
        $this->travelTo(Carbon::parse('2026-11-27 12:00:00'));
        $admin = User::factory()->create(['role_id' => 2]);

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/websites', [
                'name' => 'Northstar Studio',
                'url' => 'https://northstar.example/',
                'category' => 'Portfolio',
                'description' => 'Independent design and illustration.',
            ])
            ->assertCreated()
            ->assertJsonPath('website.creation_status', 'creating');

        $websiteId = $response->json('website.id');
        $this->assertSame(
            now()->copy()->addMinutes(10)->toIso8601String(),
            Carbon::parse($response->json('website.creation_ends_at'))->toIso8601String(),
        );
        $this->assertDatabaseCount('website_pages', 6);

        $homeContent = WebsitePage::query()
            ->where('website_id', $websiteId)
            ->where('slug', 'home')
            ->value('content');
        $this->assertStringContainsString('selected work', $homeContent);
        $this->assertStringContainsString('Independent design and illustration.', $homeContent);

        $this->assertDatabaseHas('website_pages', [
            'website_id' => $websiteId,
            'slug' => 'privacy-policy',
            'status' => 'draft',
        ]);
        $this->assertDatabaseHas('website_pages', [
            'website_id' => $websiteId,
            'slug' => 'about-us',
            'status' => 'published',
        ]);

        $this->getJson("/api/websites/{$websiteId}/creation-status")
            ->assertOk()
            ->assertJsonPath('status', 'creating')
            ->assertJsonPath('remainingSeconds', 600);

        $this->getJson('/api/websites')
            ->assertOk()
            ->assertJsonPath('websites.0.creation_status', 'creating')
            ->assertJsonPath('websites.0.creation_ends_at', $response->json('website.creation_ends_at'));

        $this->travel(10)->minutes();

        $this->getJson("/api/websites/{$websiteId}/creation-status")
            ->assertOk()
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('remainingSeconds', 0);

        $this->assertDatabaseHas('websites', [
            'id' => $websiteId,
            'creation_status' => 'ready',
        ]);
    }

    public function test_unassigned_admin_cannot_read_website_creation_status(): void
    {
        $owner = User::factory()->create(['role_id' => 2]);
        $otherAdmin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'admin_id' => $owner->id,
            'name' => 'Private site',
            'url' => 'https://private.example/',
            'creation_status' => 'creating',
            'creation_started_at' => now(),
            'creation_ends_at' => now()->addMinutes(10),
        ]);

        $this->actingAs($otherAdmin, 'sanctum')
            ->getJson("/api/websites/{$website->id}/creation-status")
            ->assertForbidden();
    }

    public function test_non_admin_cannot_create_a_website(): void
    {
        $member = User::factory()->create(['role_id' => 3]);

        $this->actingAs($member, 'sanctum')
            ->postJson('/api/websites', [
                'name' => 'Example site',
                'url' => 'https://example.com/',
            ])
            ->assertForbidden();
    }

    public function test_website_routes_require_authentication(): void
    {
        $this->getJson('/api/websites')->assertUnauthorized();
        $this->postJson('/api/websites', [])->assertUnauthorized();
        $this->getJson('/api/websites/1/creation-status')->assertUnauthorized();
        $this->getJson('/api/websites/1/design')->assertUnauthorized();
        $this->patchJson('/api/websites/1/design', [])->assertUnauthorized();
    }

    public function test_website_creation_validates_name_and_url(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/websites', [
                'name' => '',
                'url' => 'javascript:alert(1)',
            ])
            ->assertUnprocessable()
            ->assertInvalid(['name', 'url']);
    }
}
