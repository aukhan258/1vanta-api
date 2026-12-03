<?php

namespace App\Services;

use App\Models\FooterTemplate;
use App\Models\HeaderTemplate;
use App\Models\ThemePreset;
use App\Models\Website;
use App\Models\WebsitePage;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

class WebsiteDesignService
{
    private const COLOR_KEYS = [
        'primaryColor',
        'secondaryColor',
        'accentColor',
        'backgroundColor',
        'surfaceColor',
        'textColor',
        'headingColor',
        'linkColor',
        'buttonColor',
    ];

    /**
     * @return array{theme_preset_id: int|null, header_template_id: int|null, footer_template_id: int|null}
     */
    public function defaultSelections(): array
    {
        return [
            'theme_preset_id' => ThemePreset::query()
                ->where('is_active', true)
                ->where('is_default', true)
                ->value('id'),
            'header_template_id' => HeaderTemplate::query()
                ->where('is_active', true)
                ->where('is_default', true)
                ->value('id'),
            'footer_template_id' => FooterTemplate::query()
                ->where('is_active', true)
                ->where('is_default', true)
                ->value('id'),
        ];
    }

    /**
     * @return array{themes: Collection, headers: Collection, footers: Collection}
     */
    public function options(): array
    {
        return [
            'themes' => ThemePreset::query()
                ->where('is_active', true)
                ->orderByDesc('is_default')
                ->orderBy('name')
                ->get(['id', 'name', 'description', 'configuration', 'is_default']),
            'headers' => HeaderTemplate::query()
                ->where('is_active', true)
                ->orderByDesc('is_default')
                ->orderBy('name')
                ->get(['id', 'name', 'description', 'configuration', 'is_default']),
            'footers' => FooterTemplate::query()
                ->where('is_active', true)
                ->orderByDesc('is_default')
                ->orderBy('name')
                ->get(['id', 'name', 'description', 'configuration', 'is_default']),
        ];
    }

    /**
     * @return array{
     *     theme_preset_id: int|null,
     *     header_template_id: int|null,
     *     footer_template_id: int|null,
     *     primary_color: string|null,
     *     color_overrides: array,
     *     header_overrides: array,
     *     footer_overrides: array,
     *     header_menu: array,
     *     footer_menu: array,
     *     theme: array|null,
     *     header: array|null,
     *     footer: array|null
     * }
     */
    public function resolve(Website $website): array
    {
        $settings = $website->settings ?? [];
        $savedDesign = is_array($settings['design'] ?? null) ? $settings['design'] : [];

        $theme = $this->resolveTemplate(ThemePreset::class, $savedDesign['theme_preset_id'] ?? null);
        $header = $this->resolveTemplate(HeaderTemplate::class, $savedDesign['header_template_id'] ?? null);
        $footer = $this->resolveTemplate(FooterTemplate::class, $savedDesign['footer_template_id'] ?? null);
        $themeConfiguration = $theme?->configuration ?? [];
        $colorOverrides = is_array($savedDesign['color_overrides'] ?? null)
            ? $savedDesign['color_overrides']
            : [];

        if (isset($savedDesign['primary_color']) && ! isset($colorOverrides['primaryColor'])) {
            $colorOverrides['primaryColor'] = $savedDesign['primary_color'];
        }

        foreach (self::COLOR_KEYS as $colorKey) {
            if (isset($colorOverrides[$colorKey])) {
                $themeConfiguration[$colorKey] = $colorOverrides[$colorKey];
            }
        }

        $headerOverrides = is_array($savedDesign['header_overrides'] ?? null)
            ? $savedDesign['header_overrides']
            : [];
        $headerConfiguration = $header?->configuration ?? [];
        foreach (['backgroundColor', 'textColor', 'linkColor', 'buttonColor', 'buttonTextColor'] as $colorKey) {
            if (isset($headerOverrides[$colorKey])) {
                $headerConfiguration[$colorKey] = $headerOverrides[$colorKey];
            }
        }
        foreach (['logoUrl', 'showLogo', 'logoWidth', 'logoHeight', 'logoMargin', 'logoPadding'] as $settingKey) {
            if (array_key_exists($settingKey, $headerOverrides)) {
                $headerConfiguration[$settingKey] = $headerOverrides[$settingKey];
            }
        }

        $footerOverrides = is_array($savedDesign['footer_overrides'] ?? null)
            ? $savedDesign['footer_overrides']
            : [];
        $footerConfiguration = $footer?->configuration ?? [];
        foreach (['backgroundColor', 'textColor', 'linkColor'] as $colorKey) {
            if (isset($footerOverrides[$colorKey])) {
                $footerConfiguration[$colorKey] = $footerOverrides[$colorKey];
            }
        }
        foreach ([
            'logoSection',
            'navigationSections',
            'contactSection',
            'socialSection',
            'showLogo',
            'logoUrl',
            'logoWidth',
            'logoHeight',
            'logoMargin',
            'logoPadding',
            'description',
            'contactEmail',
            'contactPhone',
            'contactAddress',
            'socialLinks',
            'copyrightTemplate',
            'showPoweredBy',
        ] as $settingKey) {
            if (array_key_exists($settingKey, $footerOverrides)) {
                $footerConfiguration[$settingKey] = $footerOverrides[$settingKey];
            }
        }

        $publishedPages = $website->pages()
            ->published()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'title', 'slug', 'path'])
            ->keyBy('id');
        $savedMenu = $savedDesign['header_menu'] ?? null;
        $headerMenu = is_array($savedMenu)
            ? collect($savedMenu)
                ->map(function (mixed $item) use ($publishedPages): ?array {
                    if (! is_array($item)) {
                        return null;
                    }

                    $page = $publishedPages->get($item['page_id'] ?? null);
                    if (! $page) {
                        return null;
                    }

                    return [
                        'page_id' => $page->id,
                        'label' => $item['label'] ?? $page->title,
                        'path' => $this->pagePath($page),
                    ];
                })
                ->filter()
                ->values()
                ->all()
            : $publishedPages->map(fn (WebsitePage $page): array => [
                'page_id' => $page->id,
                'label' => $page->title,
                'path' => $this->pagePath($page),
            ])->values()->all();
        $savedFooterMenu = $savedDesign['footer_menu'] ?? null;
        $footerMenu = is_array($savedFooterMenu)
            ? collect($savedFooterMenu)
                ->map(function (mixed $item) use ($publishedPages): ?array {
                    if (! is_array($item)) {
                        return null;
                    }

                    $page = $publishedPages->get($item['page_id'] ?? null);
                    if (! $page) {
                        return null;
                    }

                    return [
                        'page_id' => $page->id,
                        'label' => $item['label'] ?? $page->title,
                        'path' => $this->pagePath($page),
                    ];
                })
                ->filter()
                ->values()
                ->all()
            : $publishedPages->map(fn (WebsitePage $page): array => [
                'page_id' => $page->id,
                'label' => $page->title,
                'path' => $this->pagePath($page),
            ])->values()->all();

        $primaryColor = $themeConfiguration['primaryColor'] ?? null;

        return [
            'theme_preset_id' => $theme?->id,
            'header_template_id' => $header?->id,
            'footer_template_id' => $footer?->id,
            'primary_color' => $primaryColor,
            'color_overrides' => $colorOverrides,
            'header_overrides' => $headerOverrides,
            'footer_overrides' => $footerOverrides,
            'header_menu' => $headerMenu,
            'footer_menu' => $footerMenu,
            'theme' => $theme
                ? [...$theme->only(['id', 'name', 'description', 'is_default']), 'configuration' => $themeConfiguration]
                : null,
            'header' => $header
                ? [...$header->only(['id', 'name', 'description', 'is_default']), 'configuration' => $headerConfiguration]
                : null,
            'footer' => $footer
                ? [...$footer->only(['id', 'name', 'description', 'is_default']), 'configuration' => $footerConfiguration]
                : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(Website $website, array $attributes): Website
    {
        $settings = $website->settings ?? [];
        $design = is_array($settings['design'] ?? null) ? $settings['design'] : [];

        if (array_key_exists('primary_color', $attributes)) {
            $attributes['color_overrides'] = [
                ...($design['color_overrides'] ?? []),
                'primaryColor' => $attributes['primary_color'],
            ];
        }

        if (array_key_exists('color_overrides', $attributes)) {
            $design['color_overrides'] = $attributes['color_overrides'];
            if (array_key_exists('primaryColor', $attributes['color_overrides'])) {
                $attributes['primary_color'] = $attributes['color_overrides']['primaryColor'];
            } else {
                unset($design['primary_color']);
            }
            unset($attributes['color_overrides']);
        }

        $settings['design'] = array_replace($design, $attributes);

        $website->update(['settings' => $settings]);

        return $website->refresh();
    }

    /**
     * @return array{header: array|null, footer: array|null}
     */
    public function layout(Website $website): array
    {
        $design = $this->resolve($website);

        return [
            'header' => $design['header'],
            'footer' => $design['footer'],
        ];
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function resolveTemplate(string $modelClass, mixed $templateId): ?Model
    {
        $query = $modelClass::query()->where('is_active', true);

        if ($templateId !== null) {
            $template = (clone $query)->find($templateId);

            if ($template !== null) {
                return $template;
            }
        }

        return $query->where('is_default', true)->first();
    }

    private function pagePath(WebsitePage $page): string
    {
        $path = $page->path ?: ($page->slug === 'home' ? '/' : '/'.$page->slug);

        return '/'.ltrim($path, '/');
    }
}
