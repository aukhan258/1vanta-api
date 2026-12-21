<?php

namespace App\Services;

use App\Models\Website;
use App\Models\WebsiteDomain;
use App\Models\WebsitePage;
use Illuminate\Support\Facades\Cache;

class WebsiteResolverService
{
    private const CACHE_TTL_SECONDS = 3600;

    public function __construct(private WebsiteDesignService $design) {}

    /**
     * Visitor flow step 1-3: resolve the incoming domain to a website + its configuration.
     *
     * @return array{website: Website|null, config: array, layout: array{header: array|null, footer: array|null}}
     */
    public function resolveWebsite(string $host): array
    {
        $host = strtolower(rtrim($host, '.'));
        $rootHost = str_starts_with($host, 'www.') ? substr($host, 4) : $host;

        $website = Cache::get(
            "website:by-host:{$host}",
            function () use ($host, $rootHost): ?Website {
                $previewWebsite = $this->resolvePreviewHost($host);
                if ($previewWebsite) {
                    return $previewWebsite->loadMissing('admin:id,firstname,lastname,email,role_id');
                }

                $domainRecord = WebsiteDomain::query()
                    ->where('domain', $rootHost)
                    ->whereIn('connection_status', ['active', 'connected'])
                    ->with('website')
                    ->first();
                $website = $domainRecord?->website;

                if (! $website || $website->status !== 'active') {
                    $website = Website::query()
                        ->active()
                        ->byDomain($host)
                        ->first();
                }

                return $website?->loadMissing('admin:id,firstname,lastname,email,role_id');
            },
        );

        return $this->resolveWebsiteRecord($website);
    }

    private function resolvePreviewHost(string $host): ?Website
    {
        $previewHost = strtolower(trim((string) config('services.website.preview_host'), '.'));
        if ($previewHost === '' || ! str_ends_with($host, '.'.$previewHost)) {
            return null;
        }

        $label = substr($host, 0, -strlen('.'.$previewHost));
        if (preg_match('/\A[a-z0-9-]+-(\d+)\z/', $label, $matches) !== 1) {
            return null;
        }

        return Website::query()->find((int) $matches[1]);
    }

    /**
     * Resolve an active website directly for its temporary path-based preview.
     *
     * @return array{website: Website|null, config: array, layout: array{header: array|null, footer: array|null}}
     */
    public function resolveWebsiteRecord(?Website $website): array
    {
        if ($website && $website->status !== 'active') {
            $website = null;
        }

        $website?->loadMissing('admin:id,firstname,lastname,email,role_id');
        $design = $website ? $this->design->resolve($website) : null;
        $config = $website ? $this->buildWebsiteConfig($website, $design) : [];
        $layout = $design
            ? ['header' => $design['header'], 'footer' => $design['footer']]
            : ['header' => null, 'footer' => null];

        return ['website' => $website, 'config' => $config, 'layout' => $layout];
    }

    /**
     * Visitor flow step 4-5: resolve the requested page by website + URL path,
     * and load its sections.
     *
     * @return array{page: WebsitePage|null, sections: array}
     */
    public function resolvePage(Website $website, string $path): array
    {
        $cacheKey = "page:by-path:website:{$website->id}:path:".md5($path);

        $result = Cache::get($cacheKey, function () use ($website, $path) {
            $page = $website->pages()
                ->published()
                ->byPath($path)
                ->first([
                    'id', 'website_id', 'title', 'slug', 'path', 'content',
                    'status', 'sort_order', 'seo_title', 'meta_description', 'featured_image',
                ]);

            $sections = $page
                ? $this->loadPageSections($page)
                : [];

            return ['page' => $page, 'sections' => $sections];
        });

        return $result;
    }

    /**
     * @return array{header: array|null, footer: array|null}
     */
    public function resolveLayout(Website $website): array
    {
        return $this->design->layout($website);
    }

    /**
     * Build the website configuration array consumed by the renderer.
     *
     * @param  array<string, mixed>  $design
     */
    private function buildWebsiteConfig(Website $website, array $design): array
    {
        return [
            'id' => $website->id,
            'admin_id' => $website->admin_id,
            'name' => $website->name,
            'domain' => $website->primary_domain ?? $website->domain,
            'url' => $website->url,
            'category' => $website->category,
            'description' => $website->description,
            'logo' => $website->logo,
            'favicon' => $website->favicon,
            'status' => $website->status,
            'language' => $website->language,
            'timezone' => $website->timezone,
            'settings' => $website->settings ?? [],
            'design' => $design,
        ];
    }

    /**
     * Load sections for a page. Sections model/table is introduced in Section 11;
     * this returns an empty array here so the resolver stays functional without it.
     */
    private function loadPageSections(WebsitePage $page): array
    {
        return [];
    }

    /**
     * Clear resolver caches when website/page content changes.
     */
    public function clearCache(?int $websiteId = null): void
    {
        if ($websiteId) {
            $website = Website::query()->with('pages:id,website_id,path')->find($websiteId);
            if ($website) {
                $this->clearCacheForWebsite($website);
            }
        }
    }

    public function clearCacheForWebsite(Website $website): void
    {
        $hosts = array_filter([
            $website->domain,
            $website->primary_domain,
            $website->domain ? 'www.'.$website->domain : null,
            $website->primary_domain ? 'www.'.$website->primary_domain : null,
            $website->url ? parse_url($website->url, PHP_URL_HOST) : null,
        ]);

        foreach ($website->domains()->pluck('domain') as $domain) {
            $hosts[] = $domain;
            $hosts[] = 'www.'.$domain;
        }

        foreach (array_unique($hosts) as $host) {
            Cache::forget('website:by-host:'.strtolower(rtrim($host, '.')));
        }

        foreach ($website->pages()->whereNotNull('path')->pluck('path') as $path) {
            Cache::forget("page:by-path:website:{$website->id}:path:".md5($path));
        }
    }

    public function clearCacheForPage(WebsitePage $page): void
    {
        if ($page->path) {
            Cache::forget("page:by-path:website:{$page->website_id}:path:".md5($page->path));
        }
    }
}
