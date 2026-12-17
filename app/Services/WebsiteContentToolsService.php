<?php

namespace App\Services;

use App\Models\Website;
use App\Models\WebsitePage;
use App\Models\WebsitePost;
use Illuminate\Support\Collection;

class WebsiteContentToolsService
{
    /**
     * @return array{url: string, page_count: int, content: string}
     */
    public function sitemap(Website $website): array
    {
        $pages = $this->publishedPages($website);
        $posts = $this->publishedPosts($website);
        $urls = $pages->map(function (WebsitePage $page) use ($website): string {
            $location = htmlspecialchars(
                $this->pageUrl($website, $page),
                ENT_XML1 | ENT_QUOTES,
                'UTF-8',
            );
            $lastModified = $page->updated_at?->toAtomString();

            return '<url><loc>'.$location.'</loc>'
                .($lastModified ? '<lastmod>'.$lastModified.'</lastmod>' : '')
                .'</url>';
        });
        if ($posts->isNotEmpty()) {
            $lastModified = $posts->max('updated_at')?->toAtomString();
            $urls->push('<url><loc>'.$this->xmlUrl($this->baseUrl($website).'/blog').'</loc>'
                .($lastModified ? '<lastmod>'.$lastModified.'</lastmod>' : '')
                .'</url>');
        }
        foreach ($posts as $post) {
            $lastModified = $post->updated_at?->toAtomString();
            $urls->push('<url><loc>'.$this->xmlUrl($this->baseUrl($website).'/blog/'.$post->slug).'</loc>'
                .($lastModified ? '<lastmod>'.$lastModified.'</lastmod>' : '')
                .'</url>');
        }

        return [
            'url' => $this->baseUrl($website).'/sitemap.xml',
            'page_count' => $pages->count() + $posts->count() + ($posts->isNotEmpty() ? 1 : 0),
            'content' => '<?xml version="1.0" encoding="UTF-8"?>'
                .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'.$urls->implode('').'</urlset>',
        ];
    }

    /**
     * @return array{url: string, page_count: int, content: string}
     */
    public function llmsTxt(Website $website): array
    {
        $pages = $this->publishedPages($website);
        $posts = $this->publishedPosts($website);
        $lines = [
            '# '.$this->cleanText($website->name),
            '',
            '> '.$this->cleanText($website->description ?: 'Official website and published pages.'),
            '',
            '## Published pages',
            '',
        ];

        foreach ($pages as $page) {
            $description = $this->cleanText($page->meta_description ?: $page->title);
            $lines[] = '- ['.$this->cleanText($page->title).']('
                .$this->pageUrl($website, $page).'): '.$description;
        }
        if ($posts->isNotEmpty()) {
            $lines[] = '';
            $lines[] = '## Published blog posts';
            $lines[] = '';
            foreach ($posts as $post) {
                $description = $this->cleanText($post->meta_description ?: $post->excerpt ?: $post->title);
                $lines[] = '- ['.$this->cleanText($post->title).']('
                    .$this->baseUrl($website).'/blog/'.$post->slug.'): '.$description;
            }
        }

        return [
            'url' => $this->baseUrl($website).'/llms.txt',
            'page_count' => $pages->count() + $posts->count(),
            'content' => implode("\n", $lines)."\n",
        ];
    }

    public function sitemapXml(Website $website): string
    {
        return $this->sitemap($website)['content'];
    }

    public function llmsText(Website $website): string
    {
        return $this->llmsTxt($website)['content'];
    }

    public function baseUrl(Website $website): string
    {
        $parsed = parse_url($website->url);
        $scheme = isset($parsed['scheme']) && in_array($parsed['scheme'], ['http', 'https'], true)
            ? $parsed['scheme']
            : 'https';
        $host = $website->primary_domain ?: ($website->domain ?: ($parsed['host'] ?? null));

        if (! is_string($host) || ! preg_match('/\A(?=.{1,253}\z)(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)(?:\.(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?))*\z/', $host)) {
            $host = $parsed['host'] ?? 'localhost';
        }

        return $scheme.'://'.$host;
    }

    private function pageUrl(Website $website, WebsitePage $page): string
    {
        $path = $page->path ?: ($page->slug === 'home' ? '/' : '/'.$page->slug);
        $path = parse_url($path, PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : '/';

        return $this->baseUrl($website).'/'.ltrim($path, '/');
    }

    private function xmlUrl(string $url): string
    {
        return htmlspecialchars($url, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * @return Collection<int, WebsitePage>
     */
    private function publishedPages(Website $website): Collection
    {
        return $website->pages()
            ->published()
            ->orderBy('sort_order')
            ->orderBy('title')
            ->get(['id', 'website_id', 'title', 'slug', 'path', 'meta_description', 'updated_at']);
    }

    /**
     * @return Collection<int, WebsitePost>
     */
    private function publishedPosts(Website $website): Collection
    {
        return $website->posts()
            ->published()
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get(['id', 'website_id', 'title', 'slug', 'excerpt', 'meta_description', 'updated_at']);
    }

    private function cleanText(string $text): string
    {
        return trim(preg_replace('/\s+/', ' ', strip_tags($text)) ?? '');
    }
}
