<?php

namespace App\Services;

use App\Models\Website;
use App\Models\WebsitePage;
use Illuminate\Database\Eloquent\Collection;

class WebsiteInternalLinkService
{
    public function __construct(private WebsitePageContentAnalyzer $contentAnalyzer) {}

    /**
     * @param  array<int, array<string, mixed>>  $aiSuggestions
     * @return array<int, array<string, mixed>>
     */
    public function suggestions(
        Website $website,
        WebsitePage $sourcePage,
        string $content,
        array $aiSuggestions = [],
    ): array {
        /** @var Collection<int, WebsitePage> $targets */
        $targets = $website->pages()
            ->published()
            ->whereKeyNot($sourcePage->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'website_id', 'title', 'slug', 'path', 'primary_keyword']);

        $existingPaths = [];
        foreach ($this->contentAnalyzer->inspect($content)['links'] as $link) {
            $path = $this->internalPath($website, $link['url']);
            if ($path !== null) {
                $existingPaths[$path] = true;
            }
        }

        $suggestions = [];
        $usedTargets = [];
        foreach ($aiSuggestions as $suggestion) {
            $target = $targets->firstWhere('id', (int) ($suggestion['target_page_id'] ?? 0));
            $anchor = is_string($suggestion['anchor_text'] ?? null)
                ? trim($suggestion['anchor_text'])
                : '';
            $path = $target ? $this->pagePath($target) : null;

            if (
                ! $target
                || ! $path
                || isset($existingPaths[$path])
                || isset($usedTargets[$target->id])
                || ! $this->isRelevantAnchor($anchor, $target)
            ) {
                continue;
            }

            $suggestions[] = $this->suggestion(
                $target,
                $path,
                $anchor,
                is_int($suggestion['section_index'] ?? null) ? $suggestion['section_index'] : null,
                'Suggested from the page-specific content and website context.',
            );
            $usedTargets[$target->id] = true;
        }

        $sourceText = $this->contentAnalyzer->inspect($content)['text'];
        foreach ($targets as $target) {
            if (count($suggestions) >= 5) {
                break;
            }
            if (isset($usedTargets[$target->id])) {
                continue;
            }

            $path = $this->pagePath($target);
            $anchor = $this->matchingAnchor($sourceText, $target);

            if (! $anchor || ! $path || isset($existingPaths[$path])) {
                continue;
            }

            $suggestions[] = $this->suggestion(
                $target,
                $path,
                $anchor,
                null,
                'A published page title or primary keyword appears in this page content.',
            );
            $usedTargets[$target->id] = true;
        }

        return array_slice($suggestions, 0, 5);
    }

    /**
     * @return array{
     *     broken_links: array<int, array<string, mixed>>,
     *     orphan_pages: array<int, array<string, mixed>>
     * }
     */
    public function auditWebsite(Website $website): array
    {
        /** @var Collection<int, WebsitePage> $sourcePages */
        $sourcePages = $website->pages()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'website_id', 'title', 'slug', 'path', 'status', 'content']);
        $publishedPages = $sourcePages
            ->filter(fn (WebsitePage $page): bool => $page->status === 'published');

        $pagesByPath = [];
        foreach ($publishedPages as $page) {
            $path = $this->pagePath($page);
            if ($path !== null) {
                $pagesByPath[$path][] = $page;
            }
        }

        $brokenLinks = [];
        $inboundPageIds = $this->navigationPageIds($website);
        foreach ($sourcePages as $page) {
            foreach ($this->contentAnalyzer->inspect((string) $page->content)['links'] as $link) {
                $path = $this->internalPath($website, $link['url']);
                if ($path === null) {
                    continue;
                }

                $targets = $pagesByPath[$path] ?? [];
                if (count($targets) === 1) {
                    $inboundPageIds[(string) $targets[0]->id] = true;

                    continue;
                }

                $brokenLinks[] = [
                    'source_page_id' => $page->id,
                    'source_page_name' => $page->title,
                    'anchor_text' => $link['anchor'],
                    'url' => $link['url'],
                    'reason' => count($targets) > 1
                        ? 'The URL matches more than one page in this website.'
                        : 'No published page in this website matches this URL.',
                ];
            }
        }

        $orphanPages = $publishedPages
            ->filter(fn (WebsitePage $page): bool => $page->slug !== 'home'
                && ! isset($inboundPageIds[(string) $page->id])
            )
            ->map(fn (WebsitePage $page): array => [
                'page_id' => $page->id,
                'page_name' => $page->title,
                'path' => $this->pagePath($page),
            ])
            ->values()
            ->all();

        return ['broken_links' => $brokenLinks, 'orphan_pages' => $orphanPages];
    }

    /**
     * @return array<string, mixed>
     */
    private function suggestion(
        WebsitePage $target,
        string $path,
        string $anchor,
        ?int $sectionIndex,
        string $reason,
    ): array {
        return [
            'target_page_id' => $target->id,
            'target_page_name' => $target->title,
            'target_path' => $path,
            'anchor_text' => $anchor,
            'section_index' => $sectionIndex,
            'reason' => $reason,
        ];
    }

    private function matchingAnchor(string $content, WebsitePage $target): ?string
    {
        foreach (array_filter([$target->title, $target->primary_keyword]) as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate !== '' && mb_stripos($content, $candidate) !== false) {
                return $candidate;
            }
        }

        return null;
    }

    private function isRelevantAnchor(string $anchor, WebsitePage $target): bool
    {
        if ($anchor === '' || mb_strlen($anchor) > 80 || preg_match('/\A(?:click here|here|read more|learn more)\z/i', $anchor)) {
            return false;
        }

        $targetTerms = $this->tokens($target->title.' '.$target->primary_keyword);
        $anchorTerms = $this->tokens($anchor);

        return count(array_intersect($anchorTerms, $targetTerms)) > 0;
    }

    /**
     * @return array<int, string>
     */
    private function tokens(string $text): array
    {
        $tokens = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($tokens, fn (string $token): bool => mb_strlen($token) > 2)));
    }

    private function pagePath(WebsitePage $page): ?string
    {
        $path = $page->path ?: ($page->slug === 'home' ? '/' : '/'.$page->slug);
        if (
            ! str_starts_with($path, '/')
            || str_starts_with($path, '//')
            || str_contains($path, '\\')
        ) {
            return null;
        }

        $path = parse_url($path, PHP_URL_PATH);

        return is_string($path) && $path !== '' ? $path : '/';
    }

    private function internalPath(Website $website, string $url): ?string
    {
        $parsed = parse_url($url);
        if (! is_array($parsed)) {
            return null;
        }

        if (isset($parsed['host'])) {
            $websiteHosts = array_filter([
                $website->primary_domain,
                $website->domain,
                parse_url($website->url, PHP_URL_HOST),
            ]);
            if (! in_array(mb_strtolower($parsed['host']), array_map('mb_strtolower', $websiteHosts), true)) {
                return null;
            }
        } elseif (! str_starts_with($url, '/') || str_starts_with($url, '//')) {
            return null;
        }

        $path = $parsed['path'] ?? '/';

        return is_string($path) ? $path : null;
    }

    /**
     * @return array<string, bool>
     */
    private function navigationPageIds(Website $website): array
    {
        $settings = $website->settings ?? [];
        $design = is_array($settings['design'] ?? null) ? $settings['design'] : [];
        $pageIds = [];

        foreach (['header_menu', 'footer_menu'] as $menu) {
            foreach (is_array($design[$menu] ?? null) ? $design[$menu] : [] as $item) {
                if (is_array($item) && isset($item['page_id'])) {
                    $pageIds[(string) $item['page_id']] = true;
                }
            }
        }

        return $pageIds;
    }
}
