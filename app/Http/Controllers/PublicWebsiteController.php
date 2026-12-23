<?php

namespace App\Http\Controllers;

use App\Models\Website;
use App\Services\WebsitePostService;
use App\Services\WebsitePublicPageRenderer;
use App\Services\WebsiteResolverService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PublicWebsiteController extends Controller
{
    public function __construct(
        private WebsiteResolverService $resolver,
        private WebsitePublicPageRenderer $renderer,
        private WebsitePostService $posts,
    ) {}

    public function __invoke(Request $request, string $path = ''): Response
    {
        $requestedPath = trim($path, '/');
        $previewBasePath = '';
        $host = strtolower(rtrim($request->getHost(), '.'));

        if (preg_match('/\Apreview\/(\d+)(?:\/(.*))?\z/', $requestedPath, $matches) === 1) {
            $website = Website::query()->find((int) $matches[1]);
            $resolved = $this->resolver->resolveWebsiteRecord($website);
            $website = $resolved['website'];
            if (! $website) {
                abort(404, 'Website not found.');
            }

            $pagePath = ! empty($matches[2]) ? '/'.trim($matches[2], '/') : '/';
            $previewBasePath = '/preview/'.$website->id;
        } else {
            if (preg_match('/\A[a-zA-Z0-9.-]+\z/', $host) !== 1) {
                abort(404);
            }

            $resolved = $this->resolver->resolveWebsite($host);
            $website = $resolved['website'];

            if (! $website) {
                $appHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
                if ($host === $appHost) {
                    return response()->view('welcome');
                }

                abort(404, 'Website not found.');
            }

            $pagePath = $path === '' ? '/' : '/'.trim($path, '/');
        }

        $blog = $this->posts->resolvePublicPath($website, $pagePath, max(1, (int) $request->query('page', 1)));
        if ($blog !== null && ($blog['mode'] ?? null) === 'post' && ! is_array($blog['post'] ?? null)) {
            abort(404);
        }
        $page = $blog === null ? $this->resolver->resolvePage($website, $pagePath)['page'] : null;
        $design = $resolved['config']['design'];
        $theme = $design['theme']['configuration'] ?? [];
        $header = $design['header']['configuration'] ?? [];
        $footer = $design['footer']['configuration'] ?? [];
        $primaryColor = $this->safeColor($theme['primaryColor'] ?? null, '#157e70');
        $logoWidth = $this->logoDimension($header['logoWidth'] ?? null);
        $logoHeight = $this->logoDimension($header['logoHeight'] ?? null);
        $footerLogoWidth = $this->logoDimension($footer['logoWidth'] ?? null);
        $footerLogoHeight = $this->logoDimension($footer['logoHeight'] ?? null);
        $publicStyle = implode(';', [
            '--public-primary:'.$primaryColor,
            '--public-background:'.$this->safeColor($theme['backgroundColor'] ?? null, '#ffffff'),
            '--public-surface:'.$this->safeColor($theme['surfaceColor'] ?? null, '#f7f9f8'),
            '--public-text:'.$this->safeColor($theme['textColor'] ?? null, '#1c302c'),
            '--public-heading:'.$this->safeColor($theme['headingColor'] ?? null, '#1c302c'),
            '--public-link:'.$this->safeColor($theme['linkColor'] ?? null, $primaryColor),
            '--public-button:'.$this->safeColor($theme['buttonColor'] ?? null, $primaryColor),
            '--public-accent:'.$this->safeColor($theme['accentColor'] ?? null, '#e9f5f2'),
            '--public-header-background:'.$this->safeColor($header['backgroundColor'] ?? null, $this->safeColor($theme['backgroundColor'] ?? null, '#ffffff')),
            '--public-header-text:'.$this->safeColor($header['textColor'] ?? null, $this->safeColor($theme['textColor'] ?? null, '#1c302c')),
            '--public-header-link:'.$this->safeColor($header['linkColor'] ?? null, $primaryColor),
            '--public-header-button:'.$this->safeColor($header['buttonColor'] ?? null, $primaryColor),
            '--public-header-button-text:'.$this->safeColor($header['buttonTextColor'] ?? null, '#ffffff'),
            '--public-logo-width:'.$logoWidth.'px',
            '--public-logo-height:'.$logoHeight.'px',
            '--public-logo-margin:'.$this->logoSpacing($header['logoMargin'] ?? null),
            '--public-logo-padding:'.$this->logoSpacing($header['logoPadding'] ?? null),
            '--public-footer-background:'.$this->safeColor($footer['backgroundColor'] ?? null, '#172e2a'),
            '--public-footer-text:'.$this->safeColor($footer['textColor'] ?? null, '#eaf3f0'),
            '--public-footer-link:'.$this->safeColor($footer['linkColor'] ?? null, '#b7dfd2'),
            '--public-footer-logo-width:'.$footerLogoWidth.'px',
            '--public-footer-logo-height:'.$footerLogoHeight.'px',
            '--public-footer-logo-margin:'.$this->logoSpacing($footer['logoMargin'] ?? null),
            '--public-footer-logo-padding:'.$this->logoSpacing($footer['logoPadding'] ?? null),
        ]);
        $headerMenu = $this->safeMenu($design['header_menu'] ?? []);
        $footerMenu = $this->safeMenu($design['footer_menu'] ?? []);
        $publicPath = static function (string $path) use ($previewBasePath): string {
            if (
                $previewBasePath === ''
                || ! str_starts_with($path, '/')
                || str_starts_with($path, '//')
            ) {
                return $path;
            }

            return rtrim($previewBasePath, '/').($path === '/' ? '/' : $path);
        };
        $contactPage = collect($footerMenu)->first(
            static fn (array $item): bool => preg_match('/contact/i', ($item['label'] ?? '').' '.($item['path'] ?? '')) === 1,
        );
        $contactAction = collect($headerMenu)->firstWhere('path', '/contact');
        $actionHref = $contactAction['path'] ?? ($headerMenu[0]['path'] ?? '/');
        $copyrightTemplate = is_string($footer['copyrightTemplate'] ?? null)
            ? $footer['copyrightTemplate']
            : '© {CURRENT_YEAR} {WEBSITE_NAME}. All Rights Reserved. | Powered by 1Vanta';
        $copyright = str_replace(
            ['{CURRENT_YEAR}', '{WEBSITE_NAME}'],
            [date('Y'), $website->name],
            $copyrightTemplate,
        );
        if (($footer['showPoweredBy'] ?? true) === false) {
            $copyright = preg_replace('/\s*\|\s*Powered by 1Vanta/i', '', $copyright) ?? $copyright;
        }

        $elements = $this->renderer->elements($page?->content);
        $customCode = $this->renderer->customCode($page?->content);

        return response()
            ->view('websites.public', [
                'website' => $website,
                'page' => $page,
                'blog' => $blog,
                'publicRenderer' => $this->renderer,
                'elements' => $elements,
                'customCode' => $customCode,
                'responsiveStyles' => $this->renderer->responsiveStyles($elements),
                'showPageTitle' => $this->renderer->shouldShowPageTitle($page?->content),
                'design' => $design,
                'theme' => $theme,
                'header' => $header,
                'footer' => $footer,
                'headerMenu' => $headerMenu,
                'footerMenu' => $footerMenu,
                'publicPath' => $publicPath,
                'previewBasePath' => $previewBasePath,
                'contactPage' => $contactPage,
                'actionHref' => $actionHref,
                'copyright' => $copyright,
                'publicStyle' => $publicStyle,
                'logoUrl' => $this->renderer->safeUrl((string) ($header['logoUrl'] ?? '')),
                'footerLogoUrl' => $this->renderer->safeUrl((string) ($footer['logoUrl'] ?? '')),
                'faviconUrl' => $this->renderer->safeUrl((string) $website->favicon),
                'logoWidth' => $logoWidth,
                'logoHeight' => $logoHeight,
                'footerLogoWidth' => $footerLogoWidth,
                'footerLogoHeight' => $footerLogoHeight,
                'headerLayout' => $this->safeClass($header['layout'] ?? null, 'logo-left-navigation-right'),
                'logoPlacement' => $this->safeClass($header['logoPlacement'] ?? null, 'left'),
                'websiteNamePlacement' => $this->safeClass($header['websiteNamePlacement'] ?? null, 'beside-logo'),
                'footerColumns' => ($footer['layout'] ?? null) === 'two-columns'
                    ? 'two'
                    : (($footer['layout'] ?? null) === 'four-columns' ? 'four' : 'three'),
                'socialLinks' => $this->socialLinks($footer['socialLinks'] ?? []),
            ])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * @return list<array{label: string, url: string}>
     */
    private function socialLinks(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $labels = [
            'facebook' => 'Facebook',
            'instagram' => 'Instagram',
            'linkedin' => 'LinkedIn',
            'youtube' => 'YouTube',
            'tiktok' => 'TikTok',
        ];

        $links = [];
        foreach ($labels as $key => $label) {
            $url = $value[$key] ?? null;
            if (! is_string($url)) {
                continue;
            }
            $safeUrl = $this->renderer->safeUrl($url);
            if ($safeUrl !== null && preg_match('/\Ahttps?:\/\//i', $safeUrl) === 1) {
                $links[] = ['label' => $label, 'url' => $safeUrl];
            }
        }

        return $links;
    }

    private function safeColor(mixed $value, string $fallback): string
    {
        if (! is_string($value)) {
            return $fallback;
        }

        $value = trim($value);

        return preg_match('/\A#(?:[\da-f]{3}|[\da-f]{6})\z/i', $value) === 1
            ? $value
            : $fallback;
    }

    /**
     * @return list<array{page_id: int|string|null, label: string, path: string}>
     */
    private function safeMenu(mixed $menu): array
    {
        if (! is_array($menu)) {
            return [];
        }

        $items = [];
        foreach ($menu as $item) {
            if (! is_array($item) || ! is_string($item['label'] ?? null) || ! is_string($item['path'] ?? null)) {
                continue;
            }

            $path = $this->renderer->safeUrl($item['path']);
            if ($path !== null) {
                $items[] = [
                    'page_id' => $item['page_id'] ?? null,
                    'label' => $item['label'],
                    'path' => $path,
                ];
            }
        }

        return $items;
    }

    private function safeClass(mixed $value, string $fallback): string
    {
        if (! is_string($value) || preg_match('/\A[a-z0-9-]{1,60}\z/i', $value) !== 1) {
            return $fallback;
        }

        return $value;
    }

    private function logoDimension(mixed $value): int
    {
        return is_numeric($value) && is_finite((float) $value)
            ? (int) max(1, min(512, (float) $value))
            : 36;
    }

    private function logoSpacing(mixed $value): string
    {
        if (! is_array($value)) {
            return '0px';
        }

        $spacing = [];
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            $dimension = $value[$side] ?? 0;
            $spacing[] = (is_numeric($dimension) && is_finite((float) $dimension)
                ? (int) max(0, min(100, (float) $dimension))
                : 0).'px';
        }

        return implode(' ', $spacing);
    }
}
