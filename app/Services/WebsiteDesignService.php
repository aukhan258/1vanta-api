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
    private const DEFAULT_SINGLE_POST_SECTIONS = [
        'title',
        'metadata',
        'excerpt',
        'categories',
        'content',
        'tags',
        'comments',
        'comment_form',
        'back_link',
    ];

    private const DEFAULT_SINGLE_POST_TITLE_BANNER = [
        'background_color' => '#17212b',
        'text_color' => '#ffffff',
        'vertical_padding' => 64,
        'background_image' => null,
        'overlay_color' => '#000000',
        'overlay_opacity' => 45,
    ];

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
     *     single_post_template: array{
     *         sections: array<int, string>,
     *         title_banner: array{background_color: string, text_color: string, vertical_padding: int, background_image: string|null, overlay_color: string, overlay_opacity: int}
     *     },
     *     theme: array|null,
     *     header: array|null,
     *     footer: array|null
     * }
     */
    public function resolve(Website $website): array
    {
        $settings = $website->settings ?? [];
        $savedDesign = is_array($settings['design'] ?? null) ? $settings['design'] : [];
        $singlePostTemplate = $this->singlePostTemplate($savedDesign['single_post_template'] ?? null);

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
            'contactWhatsApp',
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
            'single_post_template' => $singlePostTemplate,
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

        if (array_key_exists('single_post_template', $attributes)) {
            $savedTemplate = is_array($design['single_post_template'] ?? null)
                ? $design['single_post_template']
                : [];
            $incomingTemplate = $attributes['single_post_template'];
            $attributes['single_post_template'] = array_replace($savedTemplate, $incomingTemplate);
            if (is_array($incomingTemplate['title_banner'] ?? null)) {
                $savedBanner = is_array($savedTemplate['title_banner'] ?? null)
                    ? $savedTemplate['title_banner']
                    : [];
                $attributes['single_post_template']['title_banner'] = array_replace(
                    $savedBanner,
                    $incomingTemplate['title_banner'],
                );
            }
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
     * @return array{
     *     sections: array<int, string>,
     *     title_banner: array{background_color: string, text_color: string, vertical_padding: int, background_image: string|null, overlay_color: string, overlay_opacity: int}
     * }
     */
    private function singlePostTemplate(mixed $value): array
    {
        $sections = is_array($value) && is_array($value['sections'] ?? null)
            ? $value['sections']
            : self::DEFAULT_SINGLE_POST_SECTIONS;
        $sections = array_values(array_unique(array_filter(
            $sections,
            static fn (mixed $section): bool => is_string($section)
                && in_array($section, self::DEFAULT_SINGLE_POST_SECTIONS, true),
        )));

        if (! in_array('title', $sections, true)) {
            array_unshift($sections, 'title');
        }
        if (! in_array('content', $sections, true)) {
            $sections[] = 'content';
        }

        $titleBanner = is_array($value) && is_array($value['title_banner'] ?? null)
            ? $value['title_banner']
            : [];
        $backgroundColor = $titleBanner['background_color'] ?? null;
        $textColor = $titleBanner['text_color'] ?? null;
        $verticalPadding = $titleBanner['vertical_padding'] ?? null;
        $backgroundImage = $titleBanner['background_image'] ?? null;
        $overlayColor = $titleBanner['overlay_color'] ?? null;
        $overlayOpacity = $titleBanner['overlay_opacity'] ?? null;

        return [
            'sections' => $sections,
            'title_banner' => [
                'background_color' => is_string($backgroundColor)
                    && preg_match('/\A#(?:[\da-f]{3}|[\da-f]{6})\z/i', $backgroundColor)
                    ? $backgroundColor
                    : self::DEFAULT_SINGLE_POST_TITLE_BANNER['background_color'],
                'text_color' => is_string($textColor)
                    && preg_match('/\A#(?:[\da-f]{3}|[\da-f]{6})\z/i', $textColor)
                    ? $textColor
                    : self::DEFAULT_SINGLE_POST_TITLE_BANNER['text_color'],
                'vertical_padding' => is_numeric($verticalPadding)
                    ? (int) max(16, min(160, (float) $verticalPadding))
                    : self::DEFAULT_SINGLE_POST_TITLE_BANNER['vertical_padding'],
                'background_image' => $this->safeMediaImageUrl($backgroundImage)
                    ? $backgroundImage
                    : null,
                'overlay_color' => is_string($overlayColor)
                    && preg_match('/\A#(?:[\da-f]{3}|[\da-f]{6})\z/i', $overlayColor)
                    ? $overlayColor
                    : self::DEFAULT_SINGLE_POST_TITLE_BANNER['overlay_color'],
                'overlay_opacity' => is_numeric($overlayOpacity)
                    ? (int) max(0, min(100, (float) $overlayOpacity))
                    : self::DEFAULT_SINGLE_POST_TITLE_BANNER['overlay_opacity'],
            ],
        ];
    }

    private function safeMediaImageUrl(mixed $value): bool
    {
        return is_string($value)
            && (filter_var($value, FILTER_VALIDATE_URL) !== false
                && in_array(parse_url($value, PHP_URL_SCHEME), ['http', 'https'], true)
                || str_starts_with($value, '/')
                    && ! str_starts_with($value, '//')
                    && ! preg_match('/[\r\n]/', $value));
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
