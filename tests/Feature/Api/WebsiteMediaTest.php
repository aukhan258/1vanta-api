<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteMedia;
use App\Models\WebsiteTeamMember;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WebsiteMediaTest extends TestCase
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
        Storage::fake('public');
    }

    public function test_website_admin_can_upload_list_and_delete_media(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'admin_id' => $admin->id,
        ]);

        $upload = $this->actingAs($admin, 'sanctum')
            ->post("/api/websites/{$website->id}/media", [
                'file' => UploadedFile::fake()->image('hero.png'),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('media.original_name', 'hero.png')
            ->assertJsonPath('media.title', 'hero');

        $media = WebsiteMedia::query()->firstOrFail();
        Storage::disk('public')->assertExists($media->path);

        $this->patchJson("/api/websites/{$website->id}/media/{$media->id}", [
            'title' => 'Homepage hero',
            'alt_text' => 'A person walking on a mountain trail',
            'description' => 'Homepage banner photo.',
        ])
            ->assertOk()
            ->assertJsonPath('media.title', 'Homepage hero')
            ->assertJsonPath('media.alt_text', 'A person walking on a mountain trail')
            ->assertJsonPath('media.description', 'Homepage banner photo.');

        $this->getJson("/api/websites/{$website->id}/media")
            ->assertOk()
            ->assertJsonPath('can_manage', true)
            ->assertJsonPath('media.0.id', (string) $media->id)
            ->assertJsonPath('media.0.title', 'Homepage hero');

        $this->deleteJson("/api/websites/{$website->id}/media/{$media->id}")
            ->assertOk();

        $this->assertDatabaseMissing('website_media', ['id' => $media->id]);
        Storage::disk('public')->assertMissing($media->path);
        $this->assertNotEmpty($upload->json('media.url'));
    }

    public function test_assigned_page_editor_can_manage_website_media(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $member = User::factory()->create(['role_id' => 3]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'admin_id' => $admin->id,
        ]);
        WebsiteTeamMember::query()->create([
            'website_id' => $website->id,
            'user_id' => $member->id,
            'role' => 'member',
            'permissions' => ['pages:edit'],
        ]);

        $this->actingAs($member, 'sanctum')
            ->post("/api/websites/{$website->id}/media", [
                'file' => UploadedFile::fake()->image('editor.webp'),
            ], ['Accept' => 'application/json'])
            ->assertCreated();
    }

    public function test_unassigned_user_cannot_access_another_websites_media(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $otherAdmin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'admin_id' => $admin->id,
        ]);
        $member = User::factory()->create(['role_id' => 3]);
        Website::query()->create([
            'name' => 'Another site',
            'url' => 'https://another.example/',
            'admin_id' => $otherAdmin->id,
        ]);

        $this->actingAs($member, 'sanctum')
            ->getJson("/api/websites/{$website->id}/media")
            ->assertForbidden();

        $this->post("/api/websites/{$website->id}/media", [
            'file' => UploadedFile::fake()->image('private.png'),
        ], ['Accept' => 'application/json'])
            ->assertForbidden();
    }

    public function test_media_upload_rejects_non_image_files(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'admin_id' => $admin->id,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->post("/api/websites/{$website->id}/media", [
                'file' => UploadedFile::fake()->create('script.txt', 10, 'text/plain'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');
    }
}
