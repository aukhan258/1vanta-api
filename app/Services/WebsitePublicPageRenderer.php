<?php

namespace App\Services;

use JsonException;

class WebsitePublicPageRenderer
{
    private const ELEMENT_TYPES = ['container', 'heading', 'text', 'image', 'button', 'features', 'legacySection'];

    private const SECTION_TYPES = ['hero', 'text', 'image', 'features', 'callToAction', 'columns'];

    /**
     * @return list<array<string, mixed>>
     */
    public function elements(?string $content): array
    {
        $content = trim($content ?? '');
        if ($content === '') {
            return [];
        }

        try {
            $stored = json_decode($content, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->legacyTextElements($content);
        }

        if (! is_array($stored)) {
            return $this->legacyTextElements($content);
        }

        if (($stored['version'] ?? null) === 2) {
            $elements = $stored['elements'] ?? null;
            if (! is_array($elements) || ! array_is_list($elements)) {
                return [];
            }

            $normalized = [];
            foreach ($elements as $element) {
                $normalizedElement = $this->normalizeElement($element);
                if ($normalizedElement === null) {
                    return [];
                }
                $normalized[] = $normalizedElement;
            }

            return $this->countElements($normalized) <= 500 ? $normalized : [];
        }

        if (
            ($stored['version'] ?? null) === 1
            && is_array($stored['sections'] ?? null)
            && array_is_list($stored['sections'])
        ) {
            $sections = [];
            foreach ($stored['sections'] as $section) {
                $normalizedSection = $this->normalizeSection($section);
                if ($normalizedSection === null) {
                    return $this->legacyTextElements($content);
                }
                $sections[] = $this->legacyElement($normalizedSection);
            }

            return $sections;
        }

        return $this->legacyTextElements($content);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function normalizeElement(mixed $value, int $depth = 0): ?array
    {
        if (
            $depth > 16
            || ! is_array($value)
            || ! is_string($value['id'] ?? null)
            || ! in_array($value['type'] ?? null, self::ELEMENT_TYPES, true)
        ) {
            return null;
        }

        $children = $value['children'] ?? [];
        if (! is_array($children) || ! array_is_list($children) || count($children) > 100) {
            return null;
        }

        $heading = is_string($value['heading'] ?? null) ? $value['heading'] : '';
        $body = is_string($value['body'] ?? null) ? $value['body'] : '';
        $imageUrl = is_string($value['imageUrl'] ?? null) ? $value['imageUrl'] : '';
        $imageAlt = is_string($value['imageAlt'] ?? null) ? $value['imageAlt'] : '';
        $backgroundImageUrl = is_string($value['backgroundImageUrl'] ?? null) ? $value['backgroundImageUrl'] : '';
        $buttonText = is_string($value['buttonText'] ?? null) ? $value['buttonText'] : '';
        $buttonUrl = is_string($value['buttonUrl'] ?? null) ? $value['buttonUrl'] : '';
        $items = is_array($value['items'] ?? null) && array_is_list($value['items']) && $this->stringList($value['items'])
            ? $value['items']
            : [];
        $itemBackgroundImageUrls = is_array($value['itemBackgroundImageUrls'] ?? null)
            && array_is_list($value['itemBackgroundImageUrls'])
            && $this->stringList($value['itemBackgroundImageUrls'])
            ? $value['itemBackgroundImageUrls']
            : [];
        $columns = is_int($value['columns'] ?? null) ? $value['columns'] : 1;
        $columns = max(1, min(6, $columns));
        $direction = in_array($value['direction'] ?? null, ['row', 'column'], true) ? $value['direction'] : 'column';
        $customCss = is_string($value['customCss'] ?? null) ? $value['customCss'] : '';
        $interaction = in_array($value['interaction'] ?? null, ['none', 'revealOnScroll'], true)
            ? $value['interaction']
            : 'none';

        $normalizedChildren = [];
        foreach ($children as $child) {
            $normalizedChild = $this->normalizeElement($child, $depth + 1);
            if ($normalizedChild === null) {
                return null;
            }
            $normalizedChildren[] = $normalizedChild;
        }

        if (($value['type'] !== 'container' && $normalizedChildren !== [])
            || ($value['type'] === 'legacySection' && ! is_array($value['legacySection'] ?? null))) {
            return null;
        }

        $legacySection = $value['type'] === 'legacySection'
            ? $this->normalizeSection($value['legacySection'])
            : null;
        if ($value['type'] === 'legacySection' && $legacySection === null) {
            return null;
        }

        $itemBackgroundUrls = array_map(
            fn (string $url): ?string => $this->safeImageUrl($url),
            $itemBackgroundImageUrls,
        );

        return [
            'id' => $value['id'],
            'type' => $value['type'],
            'children' => $normalizedChildren,
            'heading' => $heading,
            'body' => $body,
            'imageUrl' => $this->safeUrl($imageUrl),
            'imageAlt' => $imageAlt,
            'backgroundImageUrl' => $this->safeImageUrl($backgroundImageUrl),
            'buttonText' => $buttonText,
            'buttonUrl' => $this->safeUrl($buttonUrl),
            'items' => $items,
            'itemBackgroundImageUrls' => $itemBackgroundUrls,
            'columns' => $columns,
            'direction' => $direction,
            'safeStyle' => $this->safeCss($customCss),
            'interaction' => $interaction,
            'legacySection' => $legacySection,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function normalizeSection(mixed $value): ?array
    {
        if (
            ! is_array($value)
            || ! is_string($value['id'] ?? null)
            || ! in_array($value['type'] ?? null, self::SECTION_TYPES, true)
            || ! is_string($value['heading'] ?? null)
            || ! is_string($value['body'] ?? null)
            || ! is_string($value['imageUrl'] ?? null)
            || ! is_string($value['imageAlt'] ?? null)
            || ! is_string($value['buttonText'] ?? null)
            || ! is_string($value['buttonUrl'] ?? null)
            || ! is_array($value['items'] ?? null)
            || ! array_is_list($value['items'])
            || ! $this->stringList($value['items'])
            || (isset($value['backgroundImageUrl']) && ! is_string($value['backgroundImageUrl']))
            || (isset($value['itemBackgroundImageUrls']) && (
                ! is_array($value['itemBackgroundImageUrls'])
                || ! array_is_list($value['itemBackgroundImageUrls'])
                || ! $this->stringList($value['itemBackgroundImageUrls'])
            ))
            || (isset($value['columns']) && (! is_array($value['columns']) || ! array_is_list($value['columns'])))
            || (isset($value['customCss']) && ! is_string($value['customCss']))
            || (isset($value['interaction']) && ! in_array($value['interaction'], ['none', 'revealOnScroll'], true))
        ) {
            return null;
        }

        $columns = [];
        foreach ($value['columns'] ?? [] as $column) {
            if (
                ! is_array($column)
                || ! is_string($column['id'] ?? null)
                || ! is_string($column['heading'] ?? null)
                || ! is_string($column['body'] ?? null)
                || (isset($column['backgroundImageUrl']) && ! is_string($column['backgroundImageUrl']))
            ) {
                return null;
            }

            $columns[] = [
                'id' => $column['id'],
                'heading' => $column['heading'],
                'body' => $column['body'],
                'backgroundImageUrl' => $this->safeImageUrl($column['backgroundImageUrl'] ?? ''),
            ];
        }

        if ($value['type'] === 'columns' && (count($columns) < 1 || count($columns) > 6)) {
            return null;
        }

        return [
            'id' => $value['id'],
            'type' => $value['type'],
            'heading' => $value['heading'],
            'body' => $value['body'],
            'imageUrl' => $this->safeUrl($value['imageUrl']),
            'imageAlt' => $value['imageAlt'],
            'backgroundImageUrl' => $this->safeImageUrl($value['backgroundImageUrl'] ?? ''),
            'buttonText' => $value['buttonText'],
            'buttonUrl' => $this->safeUrl($value['buttonUrl']),
            'items' => $value['items'],
            'itemBackgroundImageUrls' => array_map(
                fn (string $url): ?string => $this->safeImageUrl($url),
                $value['itemBackgroundImageUrls'] ?? [],
            ),
            'columns' => $columns,
            'safeStyle' => $this->safeCss($value['customCss'] ?? ''),
            'interaction' => $value['interaction'] ?? 'none',
        ];
    }

    /**
     * @param  list<mixed>  $items
     */
    private function stringList(array $items): bool
    {
        foreach ($items as $item) {
            if (! is_string($item)) {
                return false;
            }
        }

        return true;
    }

    public function safeUrl(string $value): ?string
    {
        $url = trim($value);
        if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20"\'<>\\\\]/', $url)) {
            return null;
        }

        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            return $url;
        }

        $parts = parse_url($url);
        if (
            ! is_array($parts)
            || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || ! isset($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            return null;
        }

        return $url;
    }

    public function safeImageUrl(string $value): ?string
    {
        $url = $this->safeUrl($value);

        return $url !== null && ! preg_match('/[(){};]/', $url) ? $url : null;
    }

    private function safeCss(string $css): string
    {
        if (strlen($css) > 1600) {
            return '';
        }

        $safe = [];
        foreach (explode(';', $css) as $declaration) {
            $parts = explode(':', $declaration, 2);
            if (count($parts) !== 2) {
                continue;
            }

            [$property, $value] = array_map('trim', $parts);
            $property = strtolower($property);
            $value = strtolower($value);
            if ($value === '') {
                continue;
            }

            $isColor = preg_match('/^(?:#[\da-f]{3,8}|(?:rgb|rgba|hsl|hsla)\([\d\s.,%+-]+\)|[a-z]{3,20})$/i', $value);
            $isLength = preg_match('/^(?:0|(?:\d+(?:\.\d+)?|\.\d+)(?:px|rem|em|%|vw|vh))$/i', $value);
            $isSpacing = count(preg_split('/\s+/', $value)) <= 4
                && collect(preg_split('/\s+/', $value))->every(
                    fn (string $part): bool => (bool) preg_match('/^(?:0|(?:\d+(?:\.\d+)?|\.\d+)(?:px|rem|em|%|vw|vh))$/i', $part),
                );

            if (in_array($property, ['color', 'background-color'], true) && $isColor) {
                $safe[] = "{$property}:{$value}";
            } elseif (in_array($property, ['padding', 'border-radius'], true) && $isSpacing) {
                $safe[] = "{$property}:{$value}";
            } elseif (
                in_array($property, ['padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'font-size'], true)
                && $isLength
            ) {
                $safe[] = "{$property}:{$value}";
            } elseif ($property === 'font-weight' && preg_match('/^(?:normal|bold|[1-9]00)$/i', $value)) {
                $safe[] = "{$property}:{$value}";
            } elseif ($property === 'line-height' && preg_match('/^(?:normal|\d+(?:\.\d+)?(?:px|rem|em|%)?)$/i', $value)) {
                $safe[] = "{$property}:{$value}";
            } elseif ($property === 'text-align' && in_array($value, ['left', 'right', 'center', 'justify', 'start', 'end'], true)) {
                $safe[] = "{$property}:{$value}";
            }
        }

        return implode(';', $safe);
    }

    /**
     * @param  array<string, mixed>  $section
     * @return array<string, mixed>
     */
    private function legacyElement(array $section): array
    {
        return [
            'id' => $section['id'],
            'type' => 'legacySection',
            'children' => [],
            'legacySection' => $section,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function legacyTextElements(string $content): array
    {
        if (trim($content) === '') {
            return [];
        }

        return [$this->legacyElement([
            'id' => 'legacy-text',
            'type' => 'text',
            'heading' => '',
            'body' => $content,
            'imageUrl' => null,
            'imageAlt' => '',
            'backgroundImageUrl' => null,
            'buttonText' => '',
            'buttonUrl' => null,
            'items' => [],
            'itemBackgroundImageUrls' => [],
            'columns' => [],
            'safeStyle' => '',
            'interaction' => 'none',
        ])];
    }

    /**
     * @param  list<array<string, mixed>>  $elements
     */
    private function countElements(array $elements): int
    {
        return array_reduce(
            $elements,
            fn (int $count, array $element): int => $count + 1 + $this->countElements($element['children']),
            0,
        );
    }
}
