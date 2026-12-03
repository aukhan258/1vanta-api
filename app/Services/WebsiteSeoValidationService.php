<?php

namespace App\Services;

use App\Models\Website;
use App\Models\WebsitePage;
use Illuminate\Support\Str;

class WebsiteSeoValidationService
{
    public function __construct(
        private WebsitePageContentAnalyzer $contentAnalyzer,
        private WebsiteInternalLinkService $internalLinks,
    ) {}

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array<int, array<string, mixed>>  $aiLinkSuggestions
     * @return array<string, mixed>
     */
    public function report(
        Website $website,
        WebsitePage $page,
        array $candidate = [],
        array $aiLinkSuggestions = [],
    ): array {
        abort_unless((int) $page->website_id === (int) $website->id, 404);

        $pageTitle = $this->candidateString($candidate, 'title', $page->title);
        $title = $this->candidateString($candidate, 'seo_title', $page->seo_title);
        $title = $title !== '' ? $title : $pageTitle;
        $description = $this->candidateString($candidate, 'meta_description', $page->meta_description);
        $keyword = $this->candidateString($candidate, 'primary_keyword', $page->primary_keyword);
        $content = $this->candidateString($candidate, 'content', (string) $page->content);
        $secondaryKeywords = $this->candidateKeywords($candidate, $page);
        $signals = $this->contentAnalyzer->inspect($content);
        $pageText = trim($pageTitle.' '.$signals['text']);
        $checks = [];

        $titleLength = mb_strlen($title);
        $checks[] = $this->check(
            'meta_title_length',
            'Meta title length',
            $titleLength === 0 ? 'needs_improvement' : ($titleLength >= 50 && $titleLength <= 60 ? 'passed' : 'warning'),
            $titleLength === 0
                ? 'Add a descriptive SEO title.'
                : "The title is {$titleLength} characters; approximately 50–60 is a useful target.",
            ['characters' => $titleLength, 'target' => '50-60'],
        );

        $descriptionLength = mb_strlen($description);
        $checks[] = $this->check(
            'meta_description_length',
            'Meta description length',
            $descriptionLength === 0 ? 'needs_improvement' : ($descriptionLength >= 140 && $descriptionLength <= 160 ? 'passed' : 'warning'),
            $descriptionLength === 0
                ? 'Add a unique description that accurately summarizes this page.'
                : "The description is {$descriptionLength} characters; approximately 140–160 is a useful target.",
            ['characters' => $descriptionLength, 'target' => '140-160'],
        );

        $duplicates = $website->pages()
            ->whereKeyNot($page->id)
            ->orderBy('id')
            ->get(['id', 'title', 'seo_title', 'meta_description'])
            ->filter(fn (WebsitePage $other): bool => $this->normalize($other->seo_title ?: $other->title) === $this->normalize($title))
            ->map(fn (WebsitePage $other): array => ['page_id' => $other->id, 'page_name' => $other->title])
            ->values()
            ->all();
        $checks[] = $this->check(
            'duplicate_meta_title',
            'Unique meta title',
            $duplicates === [] ? 'passed' : 'warning',
            $duplicates === []
                ? 'No duplicate title was found on this website.'
                : 'This title matches another page on the same website.',
            ['duplicates' => $duplicates],
        );

        $descriptionDuplicates = $description === ''
            ? []
            : $website->pages()
                ->whereKeyNot($page->id)
                ->whereNotNull('meta_description')
                ->orderBy('id')
                ->get(['id', 'title', 'meta_description'])
                ->filter(fn (WebsitePage $other): bool => $this->normalize((string) $other->meta_description) === $this->normalize($description))
                ->map(fn (WebsitePage $other): array => ['page_id' => $other->id, 'page_name' => $other->title])
                ->values()
                ->all();
        $checks[] = $this->check(
            'duplicate_meta_description',
            'Unique meta description',
            $descriptionDuplicates === [] ? 'passed' : 'warning',
            $descriptionDuplicates === []
                ? 'No duplicate description was found on this website.'
                : 'This description matches another page on the same website.',
            ['duplicates' => $descriptionDuplicates],
        );

        $checks[] = $this->check(
            'primary_keyword',
            'Primary keyword',
            $keyword === '' ? 'needs_improvement' : ($this->keywordIsRelevant($keyword, $pageText) ? 'passed' : 'warning'),
            $keyword === ''
                ? 'Choose a distinct primary keyword that matches this page.'
                : ($this->keywordIsRelevant($keyword, $pageText)
                    ? 'The primary keyword is relevant to the page content.'
                    : 'The primary keyword has little overlap with this page content.'),
        );

        $lowerKeyword = mb_strtolower($keyword);
        $checks[] = $this->check(
            'keyword_in_title',
            'Keyword in meta title',
            $keyword === '' ? 'needs_improvement' : (mb_strpos(mb_strtolower($title), $lowerKeyword) !== false ? 'passed' : 'warning'),
            $keyword !== '' && mb_strpos(mb_strtolower($title), $lowerKeyword) !== false
                ? 'The primary keyword appears in the title.'
                : 'Include the primary keyword naturally in the meta title where appropriate.',
        );
        $checks[] = $this->check(
            'keyword_in_description',
            'Keyword in meta description',
            $keyword === '' ? 'needs_improvement' : (mb_strpos(mb_strtolower($description), $lowerKeyword) !== false ? 'passed' : 'warning'),
            $keyword !== '' && mb_strpos(mb_strtolower($description), $lowerKeyword) !== false
                ? 'The primary keyword appears in the description.'
                : 'Include the primary keyword naturally in the meta description.',
        );

        $h1Count = trim($pageTitle) === '' ? 0 : 1;
        $checks[] = $this->check(
            'h1',
            'Primary H1 heading',
            $h1Count === 1 ? 'passed' : 'needs_improvement',
            $h1Count === 1 ? 'The public page has one H1 heading.' : 'Add one clear page title to serve as the H1 heading.',
            ['count' => $h1Count, 'text' => $pageTitle],
        );
        $checks[] = $this->check(
            'keyword_in_h1',
            'Keyword in H1',
            $keyword === '' ? 'needs_improvement' : (mb_strpos(mb_strtolower($pageTitle), $lowerKeyword) !== false ? 'passed' : 'warning'),
            $keyword !== '' && mb_strpos(mb_strtolower($pageTitle), $lowerKeyword) !== false
                ? 'The primary keyword appears in the H1.'
                : 'Consider including the primary keyword in the H1 when it reads naturally.',
        );

        $keywordOccurrences = $keyword === '' ? 0 : mb_substr_count(mb_strtolower($signals['text']), $lowerKeyword);
        $wordCount = count(preg_split('/\s+/u', trim($signals['text']), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $keywordStuffed = $keywordOccurrences > max(6, (int) floor($wordCount * 0.03));
        $checks[] = $this->check(
            'keyword_in_content',
            'Natural keyword use',
            $keyword === '' ? 'needs_improvement' : ($keywordOccurrences === 0 ? 'warning' : ($keywordStuffed ? 'warning' : 'passed')),
            $keyword === ''
                ? 'Set a primary keyword before evaluating its use in page content.'
                : ($keywordOccurrences === 0
                    ? 'The primary keyword was not found in the page content.'
                    : ($keywordStuffed
                        ? 'The primary keyword repeats frequently; revise for natural language.'
                        : 'The primary keyword appears naturally in page content.')),
            ['occurrences' => $keywordOccurrences],
        );

        $missingSecondary = array_values(array_filter(
            $secondaryKeywords,
            fn (string $secondary): bool => mb_strpos(mb_strtolower($signals['text']), mb_strtolower($secondary)) === false,
        ));
        $checks[] = $this->check(
            'secondary_keywords',
            'Secondary keywords',
            $missingSecondary === [] ? 'passed' : 'warning',
            $missingSecondary === []
                ? 'Secondary keywords are represented naturally in the content.'
                : 'Some secondary keywords are not present in the page content.',
            ['missing' => $missingSecondary],
        );

        $headingIssues = $this->headingIssues($signals['headings']);
        $checks[] = $this->check(
            'heading_structure',
            'Heading structure',
            $headingIssues === [] ? 'passed' : 'warning',
            $headingIssues === [] ? 'Headings follow a logical H2/H3 hierarchy without duplicates.' : implode(' ', $headingIssues),
            ['headings' => $signals['headings'], 'issues' => $headingIssues],
        );
        $checks[] = $this->check(
            'image_alt_text',
            'Image alternative text',
            collect($signals['images'])->contains(fn (array $image): bool => trim($image['alt']) === '') ? 'warning' : 'passed',
            collect($signals['images'])->contains(fn (array $image): bool => trim($image['alt']) === '')
                ? 'Add meaningful alternative text to each content image.'
                : 'Content images have alternative text.',
            ['missing_count' => collect($signals['images'])->filter(fn (array $image): bool => trim($image['alt']) === '')->count()],
        );

        $linkSuggestions = $this->internalLinks->suggestions(
            $website,
            $page,
            $content,
            $aiLinkSuggestions,
        );
        $siteLinkAudit = $this->internalLinks->auditWebsite($website);
        $pageBrokenLinks = array_values(array_filter(
            $siteLinkAudit['broken_links'],
            fn (array $link): bool => (int) $link['source_page_id'] === (int) $page->id,
        ));
        $checks[] = $this->check(
            'internal_linking',
            'Internal linking',
            $pageBrokenLinks === [] ? 'passed' : 'warning',
            $pageBrokenLinks === []
                ? 'Internal links use published pages from this website; review the contextual suggestions.'
                : 'One or more internal links do not resolve to a published page on this website.',
            [
                'suggestions' => $linkSuggestions,
                'broken_links' => $pageBrokenLinks,
                'orphan_pages' => $siteLinkAudit['orphan_pages'],
            ],
        );

        $overall = collect($checks)->contains(fn (array $check): bool => $check['status'] === 'needs_improvement')
            ? 'needs_improvement'
            : (collect($checks)->contains(fn (array $check): bool => $check['status'] === 'warning') ? 'warning' : 'passed');
        $recommendations = collect($checks)
            ->filter(fn (array $check): bool => $check['status'] !== 'passed')
            ->pluck('message')
            ->values()
            ->all();

        return [
            'overall_status' => $overall,
            'checks' => $checks,
            'internal_linking' => [
                'suggestions' => $linkSuggestions,
                'broken_links' => $pageBrokenLinks,
                'orphan_pages' => $siteLinkAudit['orphan_pages'],
            ],
            'recommendations' => $recommendations,
        ];
    }

    /**
     * @param  array<int, array{level: int, text: string}>  $headings
     * @return array<int, string>
     */
    private function headingIssues(array $headings): array
    {
        $issues = [];
        $seen = [];
        $hasH2 = false;

        foreach ($headings as $heading) {
            $normalized = $this->normalize($heading['text']);
            if (isset($seen[$normalized])) {
                $issues[] = 'Avoid repeating the same heading.';
            }
            $seen[$normalized] = true;

            if ($heading['level'] === 2) {
                $hasH2 = true;
            } elseif ($heading['level'] === 3 && ! $hasH2) {
                $issues[] = 'Use an H2 before an H3 heading.';
            }
        }

        return array_values(array_unique($issues));
    }

    private function keywordIsRelevant(string $keyword, string $content): bool
    {
        $keywordWords = $this->tokens($keyword);
        if ($keywordWords === []) {
            return false;
        }

        $contentWords = $this->tokens($content);

        return count(array_intersect($keywordWords, $contentWords)) / count($keywordWords) >= 0.5;
    }

    /**
     * @return array<int, string>
     */
    private function tokens(string $text): array
    {
        $tokens = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($tokens, fn (string $token): bool => mb_strlen($token) > 2));
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return array<int, string>
     */
    private function candidateKeywords(array $candidate, WebsitePage $page): array
    {
        $keywords = array_key_exists('secondary_keywords', $candidate)
            ? $candidate['secondary_keywords']
            : ($page->secondary_keywords ?? []);

        if (! is_array($keywords)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            fn (mixed $keyword): string => is_string($keyword) ? trim($keyword) : '',
            $keywords,
        ))));
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    private function candidateString(array $candidate, string $key, ?string $fallback): string
    {
        $value = array_key_exists($key, $candidate) ? $candidate[$key] : $fallback;

        return is_string($value) ? trim($value) : '';
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function check(string $key, string $label, string $status, string $message, array $details = []): array
    {
        return ['key' => $key, 'label' => $label, 'status' => $status, 'message' => $message] + $details;
    }

    private function normalize(string $value): string
    {
        return Str::lower(preg_replace('/\s+/u', ' ', trim($value)) ?? '');
    }
}
