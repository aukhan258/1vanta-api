<?php

namespace App\Services;

use App\Models\Website;
use App\Models\WebsitePost;
use App\Models\WebsitePostTerm;
use Illuminate\Support\Str;

class WebsitePostService
{
    private const DEFAULT_LAYOUT = [
        'content_width' => 'container',
        'sidebar_enabled' => true,
        'sidebar_sections' => ['metadata', 'categories', 'tags'],
        'sidebar_width' => 280,
        'hero_background_image' => null,
        'hero_background_color' => null,
        'hero_text_color' => null,
        'hero_overlay_color' => null,
        'hero_overlay_opacity' => null,
        'hero_vertical_padding' => null,
    ];

    /**
     * @return array{content_width: string, sidebar_enabled: bool, sidebar_sections: array<int, string>, sidebar_width: int, hero_background_image: string|null, hero_background_color: string|null, hero_text_color: string|null, hero_overlay_color: string|null, hero_overlay_opacity: int|null, hero_vertical_padding: int|null}
     */
    public function normalizeLayout(mixed $layout): array
    {
        $layout = is_array($layout) ? $layout : [];
        $contentWidth = in_array($layout['content_width'] ?? null, ['container', 'fluid'], true)
            ? $layout['content_width']
            : self::DEFAULT_LAYOUT['content_width'];
        $sidebarEnabled = is_bool($layout['sidebar_enabled'] ?? null)
            ? $layout['sidebar_enabled']
            : self::DEFAULT_LAYOUT['sidebar_enabled'];
        $sections = is_array($layout['sidebar_sections'] ?? null)
            ? array_values(array_intersect($layout['sidebar_sections'], self::DEFAULT_LAYOUT['sidebar_sections']))
            : self::DEFAULT_LAYOUT['sidebar_sections'];
        $sidebarWidth = filter_var($layout['sidebar_width'] ?? null, FILTER_VALIDATE_INT);
        if ($sidebarWidth === false || $sidebarWidth < 220 || $sidebarWidth > 420) {
            $sidebarWidth = self::DEFAULT_LAYOUT['sidebar_width'];
        }
        $heroOverlayOpacity = filter_var($layout['hero_overlay_opacity'] ?? null, FILTER_VALIDATE_INT);
        $heroVerticalPadding = filter_var($layout['hero_vertical_padding'] ?? null, FILTER_VALIDATE_INT);

        return [
            'content_width' => $contentWidth,
            'sidebar_enabled' => $sidebarEnabled,
            'sidebar_sections' => $sections,
            'sidebar_width' => $sidebarWidth,
            'hero_background_image' => $this->safeMediaImageUrl($layout['hero_background_image'] ?? null)
                ? $layout['hero_background_image']
                : null,
            'hero_background_color' => $this->safeColor($layout['hero_background_color'] ?? null),
            'hero_text_color' => $this->safeColor($layout['hero_text_color'] ?? null),
            'hero_overlay_color' => $this->safeColor($layout['hero_overlay_color'] ?? null),
            'hero_overlay_opacity' => $heroOverlayOpacity !== false && $heroOverlayOpacity >= 0 && $heroOverlayOpacity <= 100
                ? $heroOverlayOpacity
                : null,
            'hero_vertical_padding' => $heroVerticalPadding !== false && $heroVerticalPadding >= 16 && $heroVerticalPadding <= 160
                ? $heroVerticalPadding
                : null,
        ];
    }

    private function safeColor(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A#(?:[\da-f]{3}|[\da-f]{6})\z/i', $value)
            ? $value
            : null;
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

    public function syncTerms(WebsitePost $post, Website $website, array $categories, array $tags): void
    {
        $termIds = [];
        foreach (['category' => $categories, 'tag' => $tags] as $kind => $names) {
            foreach (array_unique(array_map(
                static fn (string $name): string => trim($name),
                $names,
            )) as $name) {
                if ($name === '') {
                    continue;
                }

                $slug = Str::slug($name);
                if ($slug === '') {
                    continue;
                }

                $term = WebsitePostTerm::query()->firstOrCreate(
                    ['website_id' => $website->id, 'kind' => $kind, 'slug' => $slug],
                    ['name' => $name],
                );
                $termIds[] = $term->id;
            }
        }

        $post->terms()->sync(array_values(array_unique($termIds)));
    }

    public function resolvePublicPath(Website $website, string $path, int $page = 1): ?array
    {
        $path = '/'.trim($path, '/');
        if ($path === '/') {
            $path = '/';
        }

        if ($path === '/blog') {
            $posts = $website->posts()
                ->published()
                ->with(['terms', 'author'])
                ->orderByDesc('published_at')
                ->orderByDesc('id')
                ->paginate(10, ['*'], 'page', max(1, $page));

            return [
                'mode' => 'listing',
                'posts' => $posts->getCollection()
                    ->map(fn (WebsitePost $post): array => $this->present($post))
                    ->values(),
                'pagination' => [
                    'current_page' => $posts->currentPage(),
                    'last_page' => $posts->lastPage(),
                    'has_more' => $posts->hasMorePages(),
                ],
            ];
        }

        if (! preg_match('#\A/blog/([a-z0-9]+(?:-[a-z0-9]+)*)\z#', $path, $matches)) {
            return null;
        }

        $post = $website->posts()
            ->published()
            ->with(['terms', 'author'])
            ->where('slug', $matches[1])
            ->first();

        return [
            'mode' => 'post',
            'post' => $post ? $this->present($post, true) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function present(WebsitePost $post, bool $includeComments = false): array
    {
        $terms = $post->terms;
        $result = [
            'id' => $post->id,
            'website_id' => $post->website_id,
            'author_id' => $post->author_id,
            'author_name' => $post->author
                ? trim($post->author->firstname.' '.$post->author->lastname)
                : null,
            'title' => $post->title,
            'slug' => $post->slug,
            'excerpt' => $post->excerpt,
            'content' => $this->sanitizeRichTextBlocks($post->content ?? []),
            'layout' => $this->normalizeLayout($post->layout),
            'status' => $post->status,
            'scheduled_at' => $post->scheduled_at?->toIso8601String(),
            'published_at' => $post->published_at?->toIso8601String(),
            'featured_image' => $post->featured_image,
            'allow_comments' => $post->allow_comments,
            'seo_title' => $post->seo_title,
            'meta_description' => $post->meta_description,
            'categories' => $terms->where('kind', 'category')->pluck('name')->values(),
            'tags' => $terms->where('kind', 'tag')->pluck('name')->values(),
            'created_at' => $post->created_at?->toIso8601String(),
            'updated_at' => $post->updated_at?->toIso8601String(),
        ];

        if ($includeComments) {
            $result['comments'] = $post->comments()
                ->where('status', 'approved')
                ->latest()
                ->get(['id', 'post_id', 'author_name', 'body', 'created_at'])
                ->map(fn ($comment): array => [
                    'id' => $comment->id,
                    'author_name' => $comment->author_name,
                    'body' => $comment->body,
                    'created_at' => $comment->created_at?->toIso8601String(),
                ]);
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function revisionSnapshot(WebsitePost $post): array
    {
        $post->loadMissing('terms');

        return [
            'title' => $post->title,
            'slug' => $post->slug,
            'excerpt' => $post->excerpt,
            'content' => $this->sanitizeRichTextBlocks($post->content ?? []),
            'layout' => $this->normalizeLayout($post->layout),
            'featured_image' => $post->featured_image,
            'seo_title' => $post->seo_title,
            'meta_description' => $post->meta_description,
            'allow_comments' => $post->allow_comments,
            'categories' => $post->terms->where('kind', 'category')->pluck('name')->values()->all(),
            'tags' => $post->terms->where('kind', 'tag')->pluck('name')->values()->all(),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $blocks
     * @return array<int, array<string, mixed>>
     */
    public function sanitizeRichTextBlocks(array $blocks): array
    {
        foreach ($blocks as &$block) {
            if (in_array($block['type'] ?? null, ['paragraph', 'quote'], true)
                && is_string($block['text'] ?? null)) {
                $block['text'] = $this->sanitizeRichText($block['text']);
            }
        }
        unset($block);

        return $blocks;
    }

    private function sanitizeRichText(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        $document = new \DOMDocument('1.0', 'UTF-8');
        $previousErrorMode = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML(
            '<?xml encoding="UTF-8"><div id="post-rich-text-root">'.$html.'</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD,
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrorMode);
        if (! $loaded) {
            throw new \RuntimeException('Could not sanitize rich text content.');
        }

        $root = $document->getElementById('post-rich-text-root');
        if (! $root) {
            throw new \RuntimeException('Could not locate rich text content for sanitization.');
        }
        $this->sanitizeRichTextChildren($root);

        $hasBlockElement = false;
        foreach ($root->childNodes as $child) {
            if ($child instanceof \DOMElement
                && in_array(strtoupper($child->tagName), ['BLOCKQUOTE', 'DIV', 'OL', 'P', 'UL'], true)) {
                $hasBlockElement = true;
                break;
            }
        }
        if (! $hasBlockElement && $root->hasChildNodes()) {
            $paragraph = $document->createElement('p');
            while ($root->firstChild) {
                $paragraph->appendChild($root->firstChild);
            }
            $root->appendChild($paragraph);
        }

        $result = '';
        foreach ($root->childNodes as $child) {
            $result .= $document->saveHTML($child);
        }

        return $result;
    }

    private function sanitizeRichTextChildren(\DOMNode $parent): void
    {
        $allowedTags = ['A', 'B', 'BLOCKQUOTE', 'BR', 'DEL', 'DIV', 'EM', 'I', 'LI', 'OL', 'P', 'S', 'STRONG', 'U', 'UL'];
        $blockedTags = ['IFRAME', 'OBJECT', 'SCRIPT', 'STYLE', 'SVG', 'MATH', 'TEMPLATE'];

        foreach (iterator_to_array($parent->childNodes) as $child) {
            if ($child instanceof \DOMComment) {
                $parent->removeChild($child);

                continue;
            }
            if (! $child instanceof \DOMElement) {
                continue;
            }

            $tag = strtoupper($child->tagName);
            if (in_array($tag, $blockedTags, true)) {
                $parent->removeChild($child);

                continue;
            }
            if (! in_array($tag, $allowedTags, true)) {
                while ($child->firstChild) {
                    $parent->insertBefore($child->firstChild, $child);
                }
                $parent->removeChild($child);

                continue;
            }

            $this->sanitizeRichTextChildren($child);
            $href = $tag === 'A' ? $this->safeRichTextHref($child->getAttribute('href')) : null;
            $alignment = in_array($tag, ['DIV', 'P'], true)
                ? strtolower(preg_replace('/\s+/', '', $child->getAttribute('style')) ?? '')
                : '';
            while ($child->attributes->length > 0) {
                $child->removeAttributeNode($child->attributes->item(0));
            }
            if ($tag === 'A' && $href !== null) {
                $child->setAttribute('href', $href);
            }
            if (preg_match('/\Atext-align:(left|center|right|justify);?\z/', $alignment, $matches)) {
                $child->setAttribute('style', 'text-align: '.$matches[1]);
            }
        }
    }

    private function safeRichTextHref(string $href): ?string
    {
        $href = trim($href);
        if ($href === '' || preg_match('/[\x00-\x20]/', $href)) {
            return null;
        }

        $scheme = strtolower((string) parse_url($href, PHP_URL_SCHEME));
        if (in_array($scheme, ['http', 'https'], true) && filter_var($href, FILTER_VALIDATE_URL)) {
            return $href;
        }
        if ($scheme === 'mailto' && filter_var(substr($href, 7), FILTER_VALIDATE_EMAIL)) {
            return $href;
        }
        if ($scheme === ''
            && preg_match('/\A(?:\/(?!\/)|#|\?|\.\.?\/)/', $href)) {
            return $href;
        }

        return null;
    }
}
