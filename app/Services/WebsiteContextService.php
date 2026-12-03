<?php

namespace App\Services;

use App\Models\Website;
use App\Models\WebsitePage;
use Illuminate\Database\Eloquent\Collection;

class WebsiteContextService
{
    public function __construct(private WebsitePageContentAnalyzer $contentAnalyzer) {}

    /**
     * @return array{
     *     website: array<string, mixed>,
     *     current_page: array<string, mixed>,
     *     pages: array<int, array<string, mixed>>
     * }
     */
    public function forPage(Website $website, WebsitePage $page): array
    {
        abort_unless((int) $page->website_id === (int) $website->id, 404);

        /** @var Collection<int, WebsitePage> $pages */
        $pages = $website->pages()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get([
                'id', 'website_id', 'title', 'slug', 'path', 'content', 'status',
                'seo_title', 'meta_description', 'primary_keyword', 'secondary_keywords',
            ]);

        $pageContext = $pages->map(fn (WebsitePage $websitePage): array => $this->pageContext($websitePage))
            ->values()
            ->all();
        $currentPage = collect($pageContext)->firstWhere('id', $page->id);

        abort_unless(is_array($currentPage), 404);

        return [
            'website' => [
                'id' => $website->id,
                'name' => $website->name,
                'category' => $website->category,
                'description' => $website->description,
            ],
            'current_page' => $currentPage,
            'pages' => $pageContext,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function pageContext(WebsitePage $page): array
    {
        $inspected = $this->contentAnalyzer->inspect((string) $page->content);
        $content = mb_substr($inspected['text'], 0, 4000);
        $path = $this->pagePath($page);

        return [
            'id' => $page->id,
            'name' => $page->title,
            'url' => $path,
            'description' => $page->meta_description ?: mb_substr($content ?: $page->title, 0, 320),
            'primary_keyword' => $page->primary_keyword,
            'secondary_keywords' => $page->secondary_keywords ?? [],
            'content' => $content,
            'headings' => $inspected['headings'],
            'publication_status' => $page->status ?? 'draft',
        ];
    }

    private function pagePath(WebsitePage $page): string
    {
        $path = $page->path ?: ($page->slug === 'home' ? '/' : '/'.$page->slug);

        if (! str_starts_with($path, '/') || str_starts_with($path, '//') || str_contains($path, '\\')) {
            return $page->slug === 'home' ? '/' : '/'.$page->slug;
        }

        $parsedPath = parse_url($path, PHP_URL_PATH);

        return is_string($parsedPath) && $parsedPath !== '' ? $parsedPath : '/';
    }
}
