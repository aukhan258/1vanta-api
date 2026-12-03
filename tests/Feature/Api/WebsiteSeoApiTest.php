<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteTeamMember;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WebsiteSeoApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.driver' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'seo.gemini.api_key' => 'test-gemini-api-key',
            'seo.gemini.model' => 'gemini-3.5-flash-lite',
        ]);
        DB::purge('sqlite');

        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
    }

    public function test_report_checks_metadata_and_only_uses_pages_from_the_same_website(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Dental clinic',
            'url' => 'https://clinic.example',
            'domain' => 'clinic.example',
            'admin_id' => $admin->id,
        ]);
        $page = $website->pages()->create([
            'title' => 'Dental services',
            'slug' => 'services',
            'path' => '/services',
            'status' => 'published',
            'seo_title' => 'Dental services for your family',
            'meta_description' => 'Dental services and caring support for every member of your family.',
            'primary_keyword' => 'dental services',
            'content' => json_encode([
                'version' => 1,
                'sections' => [[
                    'type' => 'text',
                    'heading' => 'Dental services',
                    'body' => 'Our dental services help patients choose the right treatment and arrange a dental appointment.',
                    'buttonText' => '',
                    'buttonUrl' => '',
                ]],
            ], JSON_THROW_ON_ERROR),
        ]);
        $website->pages()->create([
            'title' => 'Family dentistry',
            'slug' => 'family-dentistry',
            'path' => '/family-dentistry',
            'status' => 'published',
            'seo_title' => 'Dental services for your family',
            'meta_description' => 'Dental services and caring support for every member of your family.',
        ]);
        $website->pages()->create([
            'title' => 'Dental appointment booking',
            'slug' => 'appointments',
            'path' => '/appointments',
            'status' => 'published',
            'primary_keyword' => 'dental appointment',
        ]);
        $otherWebsite = Website::query()->create([
            'name' => 'Other tenant',
            'url' => 'https://other.example',
            'domain' => 'other.example',
            'admin_id' => $admin->id,
        ]);
        $otherWebsite->pages()->create([
            'title' => 'Foreign duplicate',
            'slug' => 'foreign',
            'path' => '/foreign',
            'status' => 'published',
            'seo_title' => 'Dental services for your family',
            'meta_description' => 'Dental services and caring support for every member of your family.',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/pages/{$page->id}/seo/report", [
                'seo_title' => 'Dental services for your family',
                'meta_description' => 'Dental services and caring support for every member of your family.',
                'primary_keyword' => 'dental services',
                'content' => $page->content,
            ])
            ->assertOk()
            ->assertJsonPath('report.checks.2.key', 'duplicate_meta_title')
            ->assertJsonPath('report.checks.2.status', 'warning')
            ->assertJsonPath('report.checks.3.key', 'duplicate_meta_description')
            ->assertJsonPath('report.checks.3.status', 'warning')
            ->assertJsonPath('report.checks.0.characters', mb_strlen('Dental services for your family'))
            ->assertJsonPath('report.checks.11.headings.0.text', 'Dental services')
            ->assertJsonPath('report.checks.13.suggestions.0.target_path', '/appointments')
            ->assertJsonMissing(['page_name' => 'Foreign duplicate']);
    }

    public function test_report_detects_broken_internal_links_from_draft_pages(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com',
            'domain' => 'example.com',
            'admin_id' => $admin->id,
        ]);
        $page = $website->pages()->create([
            'title' => 'Services',
            'slug' => 'services',
            'path' => '/services',
            'status' => 'draft',
            'content' => json_encode([
                'version' => 1,
                'sections' => [[
                    'type' => 'callToAction',
                    'heading' => 'Book a service',
                    'buttonText' => 'Book now',
                    'buttonUrl' => '/missing',
                ]],
            ], JSON_THROW_ON_ERROR),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/pages/{$page->id}/seo/report")
            ->assertOk()
            ->assertJsonPath('report.internal_linking.broken_links.0.source_page_id', $page->id)
            ->assertJsonPath('report.internal_linking.broken_links.0.url', '/missing');
    }

    public function test_generation_uses_gemini_with_hierarchical_context_and_resolves_links_from_database(): void
    {
        Http::preventStrayRequests();
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Dental clinic',
            'url' => 'https://clinic.example',
            'domain' => 'clinic.example',
            'admin_id' => $admin->id,
            'description' => 'A family dental practice',
        ]);
        $page = $website->pages()->create([
            'title' => 'Dental care',
            'slug' => 'dental-care',
            'path' => '/dental-care',
            'status' => 'draft',
            'content' => 'Existing saved page content',
        ]);
        $target = $website->pages()->create([
            'title' => 'Dental appointments',
            'slug' => 'appointments',
            'path' => '/appointments',
            'status' => 'published',
            'primary_keyword' => 'dental appointment',
        ]);
        $website->pages()->create([
            'title' => 'Dental care support',
            'slug' => 'care-support',
            'path' => '/care-support',
            'status' => 'published',
            'primary_keyword' => 'dental care',
        ]);
        $otherWebsite = Website::query()->create([
            'name' => 'Other tenant',
            'url' => 'https://other.example',
            'domain' => 'other.example',
            'admin_id' => $admin->id,
        ]);
        $otherWebsite->pages()->create([
            'title' => 'Foreign appointments',
            'slug' => 'appointments',
            'path' => '/appointments',
            'status' => 'published',
        ]);
        $modelOutput = json_encode([
            'page_title' => 'Dental care and appointments',
            'seo_title' => 'Dental care for your family | Clinic',
            'meta_description' => 'Explore family dental care, preventive services, and appointment options from a friendly local clinic.',
            'secondary_keywords' => ['family dental care'],
            'sections' => [[
                'type' => 'hero',
                'heading' => 'Dental care for every smile',
                'body' => 'Our dental care team provides thoughtful support for families.',
                'items' => [],
                'button_text' => '',
            ]],
            'internal_links' => [[
                'target_page_id' => $target->id,
                'section_index' => 0,
                'anchor_text' => 'Dental appointments',
                'url' => 'https://untrusted.example/fake',
            ]],
        ], JSON_THROW_ON_ERROR);
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'status' => 'completed',
                'steps' => [[
                    'type' => 'model_output',
                    'content' => [['type' => 'text', 'text' => $modelOutput]],
                ]],
            ]),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/pages/{$page->id}/generate", [
                'brief' => 'Explain the clinic services and help families understand how to arrange their dental care.',
                'primary_keyword' => 'dental care',
            ])
            ->assertOk()
            ->assertJsonPath('draft.seo.primary_keyword', 'dental care')
            ->assertJsonPath('draft.link_suggestions.0.target_page_id', $target->id)
            ->assertJsonPath('draft.link_suggestions.0.target_path', '/appointments')
            ->assertJsonPath('draft.link_suggestions.1.target_path', '/care-support')
            ->assertJsonMissing(['target_path' => 'https://untrusted.example/fake']);

        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://generativelanguage.googleapis.com/v1beta/interactions'
            && $request->hasHeader('x-goog-api-key', 'test-gemini-api-key')
            && $request['model'] === 'gemini-3.5-flash-lite'
            && $request['store'] === false
            && $request['response_format']['mime_type'] === 'application/json'
            && $request['response_format']['schema']['properties']['sections']['type'] === 'array'
            && str_contains($request['input'], 'Dental appointments')
            && ! str_contains($request['input'], 'Foreign appointments')
        );
        $this->assertSame('Existing saved page content', $page->refresh()->content);
        $this->assertNull($page->seo_title);
    }

    public function test_field_generation_returns_only_the_requested_draft_field(): void
    {
        Http::preventStrayRequests();
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Dental clinic',
            'url' => 'https://clinic.example',
            'domain' => 'clinic.example',
            'admin_id' => $admin->id,
            'description' => 'A family dental practice',
        ]);
        $page = $website->pages()->create([
            'title' => 'Dental care',
            'slug' => 'dental-care',
            'path' => '/dental-care',
            'status' => 'draft',
            'content' => 'Saved page content',
        ]);
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'status' => 'completed',
                'steps' => [[
                    'type' => 'model_output',
                    'content' => [['type' => 'text', 'text' => json_encode(['value' => 'Dental care for every family'])]],
                ]],
            ]),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/pages/{$page->id}/generate-field", [
                'field' => 'section_heading',
                'current_value' => '',
                'content' => 'Current unsaved section copy',
                'field_context' => 'Heading for the hero section.',
            ])
            ->assertOk()
            ->assertJsonPath('value', 'Dental care for every family');

        Http::assertSent(fn (ClientRequest $request): bool => $request->hasHeader('x-goog-api-key', 'test-gemini-api-key')
            && $request['response_format']['schema']['properties']['value']['type'] === 'string'
            && str_contains($request['input'], 'A family dental practice')
            && str_contains($request['input'], 'Current unsaved section copy')
        );
        $this->assertSame('Saved page content', $page->refresh()->content);
    }

    public function test_missing_gemini_api_key_returns_configuration_instructions(): void
    {
        Http::preventStrayRequests();
        config(['seo.gemini.api_key' => '']);
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com',
            'admin_id' => $admin->id,
        ]);
        $page = $website->pages()->create([
            'title' => 'Home',
            'slug' => 'home',
            'path' => '/',
            'status' => 'published',
        ]);
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/pages/{$page->id}/generate-field", [
                'field' => 'page_title',
                'current_value' => '',
                'content' => '',
            ])
            ->assertStatus(503)
            ->assertJsonPath('message', 'Google Gemini is not configured. Set GEMINI_API_KEY on the Laravel server.');
    }

    public function test_unknown_gemini_model_returns_model_configuration_instructions(): void
    {
        Http::preventStrayRequests();
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com',
            'admin_id' => $admin->id,
        ]);
        $page = $website->pages()->create([
            'title' => 'Home',
            'slug' => 'home',
            'path' => '/',
            'status' => 'published',
        ]);
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'error' => ['message' => 'Unknown model identifier'],
            ], 404),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/pages/{$page->id}/generate-field", [
                'field' => 'page_title',
                'content' => '',
            ])
            ->assertStatus(503)
            ->assertJsonPath('message', 'Google Gemini could not find the configured model. Verify GEMINI_MODEL.');
    }

    public function test_gemini_high_demand_returns_a_retry_message(): void
    {
        Http::preventStrayRequests();
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com',
            'admin_id' => $admin->id,
        ]);
        $page = $website->pages()->create([
            'title' => 'Home',
            'slug' => 'home',
            'path' => '/',
            'status' => 'published',
        ]);
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'error' => [
                    'status' => 'service_unavailable',
                    'message' => 'The model is currently experiencing high demand.',
                ],
            ], 503),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/pages/{$page->id}/generate-field", [
                'field' => 'page_title',
                'content' => '',
            ])
            ->assertStatus(503)
            ->assertJsonPath('message', 'Google Gemini is temporarily experiencing high demand. Try again shortly.');
    }

    public function test_team_member_without_page_edit_permission_cannot_generate_or_audit(): void
    {
        Http::preventStrayRequests();
        $admin = User::factory()->create(['role_id' => 2]);
        $member = User::factory()->create(['role_id' => 3]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com',
            'admin_id' => $admin->id,
        ]);
        $page = $website->pages()->create([
            'title' => 'Home',
            'slug' => 'home',
            'path' => '/',
            'status' => 'published',
        ]);
        WebsiteTeamMember::query()->create([
            'website_id' => $website->id,
            'user_id' => $member->id,
            'role' => 'editor',
            'permissions' => [],
        ]);

        $this->actingAs($member, 'sanctum')
            ->postJson("/api/websites/{$website->id}/pages/{$page->id}/seo/report")
            ->assertForbidden();

        $this->actingAs($member, 'sanctum')
            ->postJson("/api/websites/{$website->id}/pages/{$page->id}/generate", [
                'brief' => 'Write an informative and welcoming page about this website.',
                'primary_keyword' => 'website information',
            ])
            ->assertForbidden();

        $this->actingAs($member, 'sanctum')
            ->postJson("/api/websites/{$website->id}/pages/{$page->id}/generate-field", [
                'field' => 'page_title',
                'content' => '',
            ])
            ->assertForbidden();
    }

    public function test_gemini_authentication_errors_are_reported_without_exposing_provider_details(): void
    {
        Http::preventStrayRequests();

        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com',
            'admin_id' => $admin->id,
        ]);
        $page = $website->pages()->create([
            'title' => 'Home',
            'slug' => 'home',
            'path' => '/',
            'status' => 'published',
        ]);
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'error' => ['message' => 'Sensitive provider response details'],
            ], 401),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/pages/{$page->id}/generate-field", [
                'field' => 'page_title',
                'content' => '',
            ])
            ->assertStatus(503)
            ->assertJsonPath('message', 'Google Gemini rejected the API key. Verify GEMINI_API_KEY on the Laravel server.')
            ->assertJsonMissing(['message' => 'Sensitive provider response details']);
    }
}
