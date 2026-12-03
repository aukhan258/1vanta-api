<?php

namespace Tests\Feature\Api;

use App\Models\HeaderTemplate;
use App\Models\ThemePreset;
use App\Models\User;
use Database\Seeders\ThemePresetSeeder;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MasterTemplateControllerTest extends TestCase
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

    public function test_system_owner_can_create_update_and_list_global_templates(): void
    {
        $owner = User::factory()->create(['role_id' => 1]);

        $response = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/system-owner/theme-presets', [
                'name' => '1Vanta 2025',
                'description' => 'A newer teal theme.',
                'configuration' => [
                    'appearance' => 'light',
                    'primaryColor' => '#157e70',
                    'surfaceColor' => '#f7f9f8',
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('template.name', '1Vanta 2025')
            ->assertJsonPath('template.is_active', true);

        $themeId = $response->json('template.id');

        $this->putJson("/api/system-owner/theme-presets/{$themeId}", [
            'name' => '1Vanta 2025 updated',
            'configuration' => [
                'appearance' => 'dark',
                'primaryColor' => '#11695e',
            ],
        ])->assertOk()
            ->assertJsonPath('template.configuration.appearance', 'dark');

        $this->getJson('/api/system-owner/theme-presets')
            ->assertOk()
            ->assertJsonPath('themes.0.name', '1Vanta 2025 updated');
    }

    public function test_admin_cannot_manage_global_templates(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/system-owner/theme-presets')
            ->assertForbidden();

        $this->postJson('/api/system-owner/header-templates', [
            'name' => 'Admin header',
            'configuration' => ['layout' => 'logo-left-navigation-right'],
        ])->assertForbidden();
    }

    public function test_template_validation_and_deletion_protect_the_default(): void
    {
        $owner = User::factory()->create(['role_id' => 1]);
        $defaultTheme = ThemePreset::query()->create([
            'name' => '1Vanta 2021',
            'configuration' => ['primaryColor' => '#157e70'],
            'is_active' => true,
            'is_default' => true,
        ]);
        $header = HeaderTemplate::query()->create([
            'name' => 'Default header',
            'configuration' => ['backgroundColor' => '#zzzzzz'],
            'is_active' => true,
        ]);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/system-owner/theme-presets', [
                'name' => 'Invalid color',
                'configuration' => ['primaryColor' => 'javascript:alert(1)'],
            ])
            ->assertUnprocessable()
            ->assertInvalid('configuration.primaryColor');

        $this->deleteJson("/api/system-owner/theme-presets/{$defaultTheme->id}")
            ->assertStatus(409);

        $this->deleteJson("/api/system-owner/header-templates/{$header->id}")
            ->assertOk();
    }

    public function test_system_owner_can_deactivate_and_reactivate_a_template(): void
    {
        $owner = User::factory()->create(['role_id' => 1]);
        $theme = ThemePreset::query()->create([
            'name' => 'Only active theme',
            'configuration' => ['primaryColor' => '#157e70'],
            'is_active' => true,
        ]);

        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/system-owner/theme-presets/{$theme->id}/activation", [
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('template.is_active', false);

        $this->patchJson("/api/system-owner/theme-presets/{$theme->id}/activation", [
            'is_active' => true,
        ])->assertOk()
            ->assertJsonPath('template.is_active', true);
    }

    public function test_default_theme_seeder_is_repeatable_and_keeps_the_2021_preset_active(): void
    {
        $this->seed(ThemePresetSeeder::class);
        $this->seed(ThemePresetSeeder::class);

        $this->assertDatabaseCount('theme_presets', 1);
        $this->assertDatabaseHas('theme_presets', [
            'name' => '1Vanta 2021',
            'is_active' => true,
            'is_default' => true,
        ]);
        $theme = ThemePreset::query()->where('name', '1Vanta 2021')->firstOrFail();
        $this->assertSame('#157e70', $theme->configuration['primaryColor']);
    }
}
