<?php

namespace App\Services;

class WebsitePageContentAnalyzer
{
    /**
     * @return array{
     *     text: string,
     *     headings: array<int, array{level: int, text: string}>,
     *     images: array<int, array{url: string, alt: string}>,
     *     links: array<int, array{url: string, anchor: string}>
     * }
     */
    public function inspect(string $content): array
    {
        $result = ['text' => [], 'headings' => [], 'images' => [], 'links' => []];
        $stored = json_decode($content, true);

        if (is_array($stored) && ($stored['version'] ?? null) === 2 && is_array($stored['elements'] ?? null)) {
            foreach ($stored['elements'] as $element) {
                $this->inspectElement($element, $result);
            }
        } elseif (is_array($stored) && ($stored['version'] ?? null) === 1 && is_array($stored['sections'] ?? null)) {
            foreach ($stored['sections'] as $section) {
                $this->inspectSection($section, $result);
            }
        } else {
            $this->addText($content, $result);
        }

        $result['text'] = trim(implode(' ', array_filter($result['text'])));

        return $result;
    }

    /**
     * @param  array<string, mixed>|mixed  $element
     * @param  array<string, mixed>  $result
     */
    private function inspectElement(mixed $element, array &$result): void
    {
        if (! is_array($element)) {
            return;
        }

        if (($element['type'] ?? null) === 'legacySection' && is_array($element['legacySection'] ?? null)) {
            $this->inspectSection($element['legacySection'], $result);

            return;
        }

        $type = $element['type'] ?? null;
        if (in_array($type, ['heading', 'features'], true)) {
            $this->addHeading($element['heading'] ?? null, 2, $result);
        }

        $this->addText($element['body'] ?? null, $result);
        $this->addText($element['buttonText'] ?? null, $result);
        $this->addItems($element['items'] ?? null, $result);

        if ($type === 'image' && is_string($element['imageUrl'] ?? null) && $element['imageUrl'] !== '') {
            $result['images'][] = [
                'url' => $element['imageUrl'],
                'alt' => is_string($element['imageAlt'] ?? null) ? trim($element['imageAlt']) : '',
            ];
        }

        if ($type === 'button') {
            $this->addLink($element['buttonUrl'] ?? null, $element['buttonText'] ?? null, $result);
        }

        foreach (is_array($element['children'] ?? null) ? $element['children'] : [] as $child) {
            $this->inspectElement($child, $result);
        }
    }

    /**
     * @param  array<string, mixed>|mixed  $section
     * @param  array<string, mixed>  $result
     */
    private function inspectSection(mixed $section, array &$result): void
    {
        if (! is_array($section)) {
            return;
        }

        $this->addHeading($section['heading'] ?? null, 2, $result);
        $this->addText($section['body'] ?? null, $result);
        $this->addText($section['buttonText'] ?? null, $result);
        $this->addItems($section['items'] ?? null, $result);

        if (is_string($section['imageUrl'] ?? null) && $section['imageUrl'] !== '') {
            $result['images'][] = [
                'url' => $section['imageUrl'],
                'alt' => is_string($section['imageAlt'] ?? null) ? trim($section['imageAlt']) : '',
            ];
        }

        if (in_array($section['type'] ?? null, ['hero', 'callToAction'], true)) {
            $this->addLink($section['buttonUrl'] ?? null, $section['buttonText'] ?? null, $result);
        }

        foreach (is_array($section['columns'] ?? null) ? $section['columns'] : [] as $column) {
            if (! is_array($column)) {
                continue;
            }

            $this->addHeading($column['heading'] ?? null, 3, $result);
            $this->addText($column['body'] ?? null, $result);
        }
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function addHeading(mixed $value, int $level, array &$result): void
    {
        if (! is_string($value) || trim($value) === '') {
            return;
        }

        $heading = $this->cleanText($value);
        $result['headings'][] = ['level' => $level, 'text' => $heading];
        $result['text'][] = $heading;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function addItems(mixed $items, array &$result): void
    {
        if (! is_array($items)) {
            return;
        }

        foreach ($items as $item) {
            $this->addText($item, $result);
        }
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function addText(mixed $value, array &$result): void
    {
        if (is_string($value) && trim($value) !== '') {
            $result['text'][] = $this->cleanText($value);
        }
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function addLink(mixed $url, mixed $anchor, array &$result): void
    {
        if (is_string($url) && trim($url) !== '') {
            $result['links'][] = [
                'url' => trim($url),
                'anchor' => is_string($anchor) ? $this->cleanText($anchor) : '',
            ];
        }
    }

    private function cleanText(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }
}
