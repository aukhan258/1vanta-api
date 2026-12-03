<?php

namespace Database\Seeders;

use App\Models\FooterTemplate;
use App\Models\HeaderTemplate;
use Illuminate\Database\Seeder;

class MasterTemplateDefaultsSeeder extends Seeder
{
    public function run(): void
    {
        HeaderTemplate::query()->firstOrCreate(
            ['name' => '1Vanta Classic Header'],
            [
                'description' => 'A responsive header with a left-aligned logo and clear navigation.',
                'configuration' => [
                    'layout' => 'logo-left-navigation-right',
                    'logoPlacement' => 'left',
                    'websiteNamePlacement' => 'beside-logo',
                    'navigationLayout' => 'horizontal',
                    'desktopLayout' => 'full-navigation',
                    'tabletLayout' => 'compact',
                    'mobileLayout' => 'logo-menu-button',
                    'mobileNavigation' => 'drawer',
                    'backgroundColor' => '#ffffff',
                    'textColor' => '#1c302c',
                    'buttonColor' => '#157e70',
                    'buttonTextColor' => '#ffffff',
                    'spacing' => 'comfortable',
                    'alignment' => 'center',
                    'direction' => 'ltr',
                ],
                'is_active' => true,
                'is_default' => true,
            ],
        );

        FooterTemplate::query()->firstOrCreate(
            ['name' => '1Vanta Classic Footer'],
            [
                'description' => 'A responsive three-column footer with a separate branded copyright bar.',
                'configuration' => [
                    'layout' => 'three-columns',
                    'logoSection' => true,
                    'navigationSections' => true,
                    'contactSection' => true,
                    'socialSection' => false,
                    'backgroundColor' => '#172e2a',
                    'textColor' => '#eaf3f0',
                    'linkColor' => '#b7dfd2',
                    'spacing' => 'comfortable',
                    'alignment' => 'start',
                    'direction' => 'ltr',
                    'copyrightTemplate' => '© {CURRENT_YEAR} {WEBSITE_NAME}. All Rights Reserved. | Powered by 1Vanta',
                    'showPoweredBy' => true,
                ],
                'is_active' => true,
                'is_default' => true,
            ],
        );
    }
}
