<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteTeamMember;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WebsiteTeamMemberTest extends TestCase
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

    public function test_admin_can_add_team_member_to_website(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $member = User::factory()->create(['role_id' => 3]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'admin_id' => $admin->id,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/team-members", [
                'email' => $member->email,
                'role' => 'member',
                'permissions' => ['pages:edit'],
            ])
            ->assertCreated()
            ->assertJsonPath('team_member.user.email', $member->email)
            ->assertJsonPath('team_member.role', 'member');

        $this->assertDatabaseHas('website_team_members', [
            'website_id' => $website->id,
            'user_id' => $member->id,
        ]);
    }

    public function test_team_member_cannot_add_team_members(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $member = User::factory()->create(['role_id' => 3]);
        $anotherMember = User::factory()->create(['role_id' => 3]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'admin_id' => $admin->id,
        ]);

        \App\Models\WebsiteTeamMember::query()->create([
            'website_id' => $website->id,
            'user_id' => $member->id,
            'role' => 'member',
        ]);

        $this->actingAs($member, 'sanctum')
            ->postJson("/api/websites/{$website->id}/team-members", [
                'email' => $anotherMember->email,
                'role' => 'member',
            ])
            ->assertForbidden();
    }

    public function test_team_member_from_other_website_cannot_access(): void
    {
        $adminA = User::factory()->create(['role_id' => 2]);
        $adminB = User::factory()->create(['role_id' => 2]);
        $memberA = User::factory()->create(['role_id' => 3]);
        $websiteA = Website::query()->create([
            'name' => 'Site A',
            'url' => 'https://site-a.com/',
            'admin_id' => $adminA->id,
        ]);
        $websiteB = Website::query()->create([
            'name' => 'Site B',
            'url' => 'https://site-b.com/',
            'admin_id' => $adminB->id,
        ]);

        \App\Models\WebsiteTeamMember::query()->create([
            'website_id' => $websiteA->id,
            'user_id' => $memberA->id,
            'role' => 'member',
        ]);

        $this->actingAs($memberA, 'sanctum')
            ->getJson("/api/websites/{$websiteB->id}/pages")
            ->assertForbidden();
    }

    public function test_system_owner_can_view_all_websites(): void
    {
        $owner = User::factory()->create(['role_id' => 1]);
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'admin_id' => $admin->id,
        ]);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/websites')
            ->assertOk()
            ->assertJsonCount(1, 'websites');
    }

    public function test_admin_only_sees_own_websites(): void
    {
        $adminA = User::factory()->create(['role_id' => 2]);
        $adminB = User::factory()->create(['role_id' => 2]);
        Website::query()->create([
            'name' => 'Site A',
            'url' => 'https://site-a.com/',
            'admin_id' => $adminA->id,
        ]);
        Website::query()->create([
            'name' => 'Site B',
            'url' => 'https://site-b.com/',
            'admin_id' => $adminB->id,
        ]);

        $this->actingAs($adminA, 'sanctum')
            ->getJson('/api/websites')
            ->assertOk()
            ->assertJsonCount(1, 'websites')
            ->assertJsonPath('websites.0.name', 'Site A');
    }

    public function test_team_member_cannot_create_website(): void
    {
        $member = User::factory()->create(['role_id' => 3]);

        $this->actingAs($member, 'sanctum')
            ->postJson('/api/websites', [
                'name' => 'Unauthorized site',
                'url' => 'https://unauthorized.com/',
            ])
            ->assertForbidden();
    }

    public function test_admin_can_update_own_website(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Original name',
            'url' => 'https://original.com/',
            'admin_id' => $admin->id,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/websites/{$website->id}", [
                'name' => 'Updated name',
            ])
            ->assertOk()
            ->assertJsonPath('website.name', 'Updated name');
    }

    public function test_admin_cannot_update_another_admin_website(): void
    {
        $adminA = User::factory()->create(['role_id' => 2]);
        $adminB = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Site A',
            'url' => 'https://site-a.com/',
            'admin_id' => $adminA->id,
        ]);

        $this->actingAs($adminB, 'sanctum')
            ->putJson("/api/websites/{$website->id}", [
                'name' => 'Hacked name',
            ])
            ->assertForbidden();
    }

    public function test_team_member_can_view_assigned_website(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $member = User::factory()->create(['role_id' => 3]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'admin_id' => $admin->id,
        ]);

        \App\Models\WebsiteTeamMember::query()->create([
            'website_id' => $website->id,
            'user_id' => $member->id,
            'role' => 'member',
        ]);

        $this->actingAs($member, 'sanctum')
            ->getJson("/api/websites/{$website->id}")
            ->assertOk()
            ->assertJsonPath('website.name', 'Example site');
    }

    public function test_team_member_cannot_manage_team_members(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $member = User::factory()->create(['role_id' => 3]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'admin_id' => $admin->id,
        ]);

        \App\Models\WebsiteTeamMember::query()->create([
            'website_id' => $website->id,
            'user_id' => $member->id,
            'role' => 'member',
        ]);

        $this->actingAs($member, 'sanctum')
            ->getJson("/api/websites/{$website->id}/team-members")
            ->assertForbidden();
    }

    public function test_admin_can_remove_team_member(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $member = User::factory()->create(['role_id' => 3]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'admin_id' => $admin->id,
        ]);

        $teamMember = \App\Models\WebsiteTeamMember::query()->create([
            'website_id' => $website->id,
            'user_id' => $member->id,
            'role' => 'member',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/websites/{$website->id}/team-members/{$teamMember->id}")
            ->assertOk();

        $this->assertDatabaseMissing('website_team_members', [
            'id' => $teamMember->id,
        ]);
    }

    public function test_cannot_assign_nonexistent_user_as_team_member(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'admin_id' => $admin->id,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/team-members", [
                'email' => 'nonexistent@example.com',
                'role' => 'member',
            ])
            ->assertUnprocessable();
    }

    public function test_admin_can_list_team_members(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $member = User::factory()->create(['role_id' => 3]);
        $website = Website::query()->create([
            'name' => 'Example site',
            'url' => 'https://example.com/',
            'admin_id' => $admin->id,
        ]);

        \App\Models\WebsiteTeamMember::query()->create([
            'website_id' => $website->id,
            'user_id' => $member->id,
            'role' => 'member',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/websites/{$website->id}/team-members")
            ->assertOk()
            ->assertJsonCount(1, 'team_members');
    }
}