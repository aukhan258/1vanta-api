<?php

namespace Database\Seeders;

use App\Models\ThemePreset;
use Illuminate\Database\Seeder;

class ThemePresetSeeder extends Seeder
{
    public function run(): void
    {
        ThemePreset::query()->firstOrCreate(
            ['name' => '1Vanta 2021'],
            [
                'description' => 'The original 1Vanta teal light theme.',
                'configuration' => [
                    'appearance' => 'light',
                    'primaryColor' => '#157e70',
                    'secondaryColor' => '#11695e',
                    'accentColor' => '#e9f5f2',
                    'backgroundColor' => '#ffffff',
                    'surfaceColor' => '#f7f9f8',
                    'textColor' => '#1c302c',
                    'headingColor' => '#1c302c',
                    'linkColor' => '#157e70',
                    'buttonColor' => '#157e70',
                ],
                'is_active' => true,
                'is_default' => true,
            ],
        );
    }
}
