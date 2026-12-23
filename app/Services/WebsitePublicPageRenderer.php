<?php

namespace App\Services;

use JsonException;

class WebsitePublicPageRenderer
{
    private const ELEMENT_TYPES = ['container', 'heading', 'text', 'image', 'button', 'features', 'legacySection'];

    private const BUILDER_ELEMENT_TYPES = [
        'container',
        'heading',
        'text',
        'image',
        'carousel',
        'testimonialCarousel',
        'accordion',
        'button',
        'features',
        'anchor',
        'video',
        'divider',
        'spacer',
        'icon',
        'htmlElement',
        'legacySection',
    ];

    private const HTML_ELEMENT_TAGS = [
        'address', 'article', 'aside', 'blockquote', 'button', 'code', 'div',
        'em', 'figcaption', 'figure', 'footer', 'h1', 'h2', 'h3', 'h4',
        'header', 'label', 'li', 'main', 'nav', 'ol', 'p', 'pre', 'section',
        'small', 'span', 'strong', 'time', 'ul',
    ];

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

        if (in_array($stored['version'] ?? null, [2, 3], true)) {
            $elements = $stored['elements'] ?? null;
            if (! is_array($elements) || ! array_is_list($elements)) {
                return [];
            }

            $normalized = [];
            foreach ($elements as $element) {
                $normalizedElement = $stored['version'] === 2
                    ? $this->normalizeElement($element)
                    : $this->normalizeBuilderElement($element);
                if ($normalizedElement === null) {
                    return [];
                }
                $normalized[] = $normalizedElement;
            }

            if ($this->countElements($normalized) > 500) {
                return [];
            }

            return $stored['version'] === 3
                ? $this->addPublicStyleClasses($normalized)
                : $normalized;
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
     * @param  list<array<string, mixed>>  $elements
     */
    public function responsiveStyles(array $elements): string
    {
        $tabletRules = [];
        $mobileRules = [];
        $hoverRules = [];
        $this->collectResponsiveStyles($elements, $tabletRules, $mobileRules, $hoverRules, true);

        $styles = [];
        if ($tabletRules !== []) {
            $styles[] = '@media (max-width: 900px) {'.implode("\n", $tabletRules).'}';
        }
        if ($mobileRules !== []) {
            $styles[] = '@media (max-width: 600px) {'.implode("\n", $mobileRules).'}';
        }
        if ($hoverRules !== []) {
            $styles[] = implode("\n", $hoverRules);
        }

        return implode("\n", $styles);
    }

    public function shouldShowPageTitle(?string $content): bool
    {
        try {
            $stored = json_decode(trim($content ?? ''), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return true;
        }

        return is_array($stored)
            && ($stored['version'] ?? null) === 3
            && is_bool($stored['showPageTitle'] ?? null)
            ? $stored['showPageTitle']
            : true;
    }

    /**
     * @return array{html: string, css: string, javascript: string}
     */
    public function customCode(?string $content): array
    {
        $emptyCode = ['html' => '', 'css' => '', 'javascript' => ''];

        try {
            $stored = json_decode(trim($content ?? ''), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $emptyCode;
        }

        if (
            ! is_array($stored)
            || ($stored['version'] ?? null) !== 3
            || ! is_array($stored['customCode'] ?? null)
        ) {
            return $emptyCode;
        }

        $customCode = $stored['customCode'];
        foreach (array_keys($emptyCode) as $field) {
            if (! is_string($customCode[$field] ?? null)) {
                return $emptyCode;
            }
        }

        $css = $customCode['css'];
        if (trim($css) === '') {
            $css = implode("\n\n", $this->customStylesheets($stored['elements'] ?? []));
        }

        return [
            'html' => $customCode['html'],
            'css' => $css,
            'javascript' => $customCode['javascript'],
        ];
    }

    /**
     * @return list<string>
     */
    private function customStylesheets(mixed $elements, int $depth = 0): array
    {
        if (! is_array($elements) || $depth > 16) {
            return [];
        }

        $stylesheets = [];
        foreach ($elements as $element) {
            if (! is_array($element)) {
                continue;
            }

            $css = $element['customCss'] ?? null;
            if (is_string($css) && preg_match('/\{[^{}]*\}/s', $css) === 1) {
                $stylesheets[] = $css;
            }

            $stylesheets = [
                ...$stylesheets,
                ...$this->customStylesheets($element['children'] ?? [], $depth + 1),
            ];
        }

        return $stylesheets;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function normalizeBuilderElement(mixed $value, int $depth = 0): ?array
    {
        if (
            $depth > 16
            || ! is_array($value)
            || ! is_string($value['id'] ?? null)
            || ! in_array($value['type'] ?? null, self::BUILDER_ELEMENT_TYPES, true)
        ) {
            return null;
        }

        $type = $value['type'];
        $children = $value['children'] ?? [];
        if (
            ! is_array($children)
            || ! array_is_list($children)
            || count($children) > 100
            || (! in_array($type, ['container', 'htmlElement'], true) && $children !== [])
        ) {
            return null;
        }

        foreach (['heading', 'body', 'imageUrl', 'imageAlt', 'backgroundImageUrl', 'buttonText', 'buttonUrl'] as $field) {
            if (isset($value[$field]) && ! is_string($value[$field])) {
                return null;
            }
        }

        $items = $value['items'] ?? [];
        $itemBackgroundImageUrls = $value['itemBackgroundImageUrls'] ?? [];
        if (
            ! is_array($items)
            || ! array_is_list($items)
            || ! $this->stringList($items)
            || ! is_array($itemBackgroundImageUrls)
            || ! array_is_list($itemBackgroundImageUrls)
            || ! $this->stringList($itemBackgroundImageUrls)
            || (isset($value['columns']) && (! is_int($value['columns']) || $value['columns'] < 1 || $value['columns'] > 12))
            || (isset($value['columnWidths']) && (
                ! is_array($value['columnWidths'])
                || ! array_is_list($value['columnWidths'])
                || count($value['columnWidths']) > 12
                || collect($value['columnWidths'])->contains(
                    fn (mixed $width): bool => (! is_int($width) && ! is_float($width))
                        || ! is_finite((float) $width)
                        || $width < 5
                        || $width > 100,
                )
            ))
            || (isset($value['direction']) && ! in_array($value['direction'], ['row', 'column'], true))
            || (isset($value['customCss']) && ! is_string($value['customCss']))
            || (isset($value['tabletCss']) && ! is_string($value['tabletCss']))
            || (isset($value['mobileCss']) && ! is_string($value['mobileCss']))
            || (isset($value['hoverCss']) && ! is_string($value['hoverCss']))
            || (isset($value['interaction']) && ! in_array($value['interaction'], ['none', 'revealOnScroll'], true))
            || (isset($value['tag']) && ! in_array($value['tag'], self::HTML_ELEMENT_TAGS, true))
        ) {
            return null;
        }

        $normalizedChildren = [];
        foreach ($children as $child) {
            $normalizedChild = $this->normalizeBuilderElement($child, $depth + 1);
            if ($normalizedChild === null) {
                return null;
            }
            $normalizedChildren[] = $normalizedChild;
        }

        $accordionItems = $value['accordionItems'] ?? [];
        if (! is_array($accordionItems) || ! array_is_list($accordionItems) || count($accordionItems) > 100) {
            return null;
        }
        foreach ($accordionItems as $item) {
            if (! is_array($item) || ! is_string($item['title'] ?? null) || ! is_string($item['content'] ?? null)) {
                return null;
            }
        }

        $carouselSlides = $value['carouselSlides'] ?? [];
        if (! is_array($carouselSlides) || ! array_is_list($carouselSlides) || count($carouselSlides) > 100) {
            return null;
        }
        foreach ($carouselSlides as $slide) {
            if (
                ! is_array($slide)
                || ! is_string($slide['imageUrl'] ?? null)
                || ! is_string($slide['heading'] ?? null)
                || ! is_string($slide['caption'] ?? null)
            ) {
                return null;
            }
        }
        if ($type === 'carousel' && $carouselSlides === []) {
            $carouselSlides = array_map(
                static fn (string $imageUrl): array => ['imageUrl' => $imageUrl, 'heading' => '', 'caption' => ''],
                $items,
            );
        }

        $testimonials = $value['testimonials'] ?? [];
        if (! is_array($testimonials) || ! array_is_list($testimonials) || count($testimonials) > 50) {
            return null;
        }
        foreach ($testimonials as $testimonial) {
            if (
                ! is_array($testimonial)
                || ! is_string($testimonial['quote'] ?? null)
                || ! is_string($testimonial['name'] ?? null)
                || ! is_string($testimonial['role'] ?? null)
            ) {
                return null;
            }
        }

        if (isset($value['legacySection']) && $type === 'legacySection') {
            $legacySection = $this->normalizeSection($value['legacySection']);
            if ($legacySection === null) {
                return null;
            }
        } elseif ($type === 'legacySection') {
            return null;
        } else {
            $legacySection = null;
        }

        $columns = $value['columns'] ?? 1;
        $columnWidths = $value['columnWidths'] ?? [];
        $direction = $value['direction'] ?? 'column';
        $gridTemplateColumns = 'minmax(0, 1fr)';
        if ($direction === 'row') {
            $gridTemplateColumns = count($columnWidths) === $columns
                ? implode(' ', array_map(
                    fn (int|float $width): string => 'minmax(0, '.$this->cssNumber((float) $width).'fr)',
                    $columnWidths,
                ))
                : 'repeat('.$columns.', minmax(0, 1fr))';
        }

        $customClass = is_string($value['customClass'] ?? null) ? $value['customClass'] : '';
        $customClass = preg_match('/\A[A-Za-z0-9 _-]{0,255}\z/', $customClass) === 1 ? $customClass : '';
        $customId = is_string($value['customId'] ?? null) ? $value['customId'] : '';
        $customId = preg_match('/\A[A-Za-z][A-Za-z0-9_.:-]{0,127}\z/', $customId) === 1 ? $customId : '';
        $customCss = $value['customCss'] ?? '';
        $autoplayInterval = $value['autoplayIntervalMs'] ?? 8000;

        return [
            'builderVersion' => 3,
            'id' => $value['id'],
            'type' => $type,
            'children' => $normalizedChildren,
            'tag' => $value['tag'] ?? 'div',
            'heading' => $value['heading'] ?? '',
            'body' => $value['body'] ?? '',
            'imageUrl' => $this->safeUrl($value['imageUrl'] ?? ''),
            'imageAlt' => $value['imageAlt'] ?? '',
            'videoUrl' => $this->safeUrl(is_string($value['videoUrl'] ?? null) ? $value['videoUrl'] : ''),
            'backgroundImageUrl' => $this->safeImageUrl($value['backgroundImageUrl'] ?? ''),
            'buttonText' => $value['buttonText'] ?? '',
            'buttonUrl' => $this->safeUrl($value['buttonUrl'] ?? ''),
            'items' => $items,
            'itemBackgroundImageUrls' => array_map(
                fn (string $url): ?string => $this->safeImageUrl($url),
                $itemBackgroundImageUrls,
            ),
            'accordionItems' => $accordionItems,
            'carouselSlides' => array_map(
                fn (array $slide): array => [
                    'imageUrl' => $this->safeImageUrl($slide['imageUrl']),
                    'heading' => $slide['heading'],
                    'caption' => $slide['caption'],
                ],
                $carouselSlides,
            ),
            'testimonials' => $testimonials,
            'autoplayEnabled' => is_bool($value['autoplayEnabled'] ?? null)
                ? $value['autoplayEnabled']
                : $type === 'testimonialCarousel',
            'autoplayIntervalMs' => is_int($autoplayInterval) && $autoplayInterval >= 2500 && $autoplayInterval <= 20000
                ? $autoplayInterval
                : 8000,
            'carouselStyle' => in_array($value['carouselStyle'] ?? null, ['2d', '3d'], true)
                ? $value['carouselStyle']
                : '2d',
            'columns' => $columns,
            'columnWidths' => $columnWidths,
            'gridTemplateColumns' => $gridTemplateColumns,
            'direction' => $direction,
            'safeStyle' => $this->safeBuilderCss($customCss),
            'tabletStyle' => $this->safeBuilderCss($value['tabletCss'] ?? ''),
            'mobileStyle' => $this->safeBuilderCss($value['mobileCss'] ?? ''),
            'hoverStyle' => $this->safeBuilderCss($value['hoverCss'] ?? ''),
            'customClass' => $customClass,
            'customId' => $customId,
            'interaction' => $value['interaction'] ?? 'none',
            'legacySection' => $legacySection,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $elements
     * @param  list<string>  $tabletRules
     * @param  list<string>  $mobileRules
     * @param  list<string>  $hoverRules
     */
    private function collectResponsiveStyles(
        array $elements,
        array &$tabletRules,
        array &$mobileRules,
        array &$hoverRules,
        bool $isMainSection,
    ): void {
        foreach ($elements as $element) {
            $selectorClass = $element['publicStyleClass'] ?? null;
            if (is_string($selectorClass) && preg_match('/\Awebsite-public-builder-[\d-]+\z/', $selectorClass) === 1) {
                $selector = '.'.$selectorClass;
                $tabletStyle = $this->responsiveBuilderCss($element['tabletStyle'] ?? '', $isMainSection);
                $mobileStyle = $this->responsiveBuilderCss($element['mobileStyle'] ?? '', $isMainSection);
                $hoverStyle = $element['hoverStyle'] ?? '';

                if ($tabletStyle !== '') {
                    $tabletRules[] = $selector.'{'.$this->importantCss($tabletStyle).'}';
                }
                if ($mobileStyle !== '') {
                    $mobileRules[] = $selector.'{'.$this->importantCss($mobileStyle).'}';
                }
                if (is_string($hoverStyle) && $hoverStyle !== '') {
                    $hoverRules[] = $selector.'{transition:background-color 160ms ease,color 160ms ease,border-color 160ms ease,box-shadow 160ms ease,opacity 160ms ease,transform 160ms ease}';
                    $hoverRules[] = $selector.':hover{'.$hoverStyle.'}';
                }
            }

            $this->collectResponsiveStyles(
                $element['children'] ?? [],
                $tabletRules,
                $mobileRules,
                $hoverRules,
                false,
            );
        }
    }

    /**
     * @param  list<array<string, mixed>>  $elements
     * @return list<array<string, mixed>>
     */
    private function addPublicStyleClasses(array $elements, string $parentPath = ''): array
    {
        $styledElements = [];
        foreach ($elements as $index => $element) {
            $path = $parentPath === '' ? (string) $index : $parentPath.'-'.$index;
            $element['publicStyleClass'] = 'website-public-builder-'.$path;
            $element['children'] = $this->addPublicStyleClasses($element['children'], $path);
            $styledElements[] = $element;
        }

        return $styledElements;
    }

    private function responsiveBuilderCss(mixed $style, bool $isMainSection): string
    {
        if (! is_string($style) || ! $isMainSection || $style === '') {
            return is_string($style) ? $style : '';
        }

        return preg_replace_callback(
            '/(^|;)transform:([^;]+)/i',
            static function (array $matches): string {
                $transform = trim(preg_replace('/(?:^|\s)rotate(?:x|y|z)?\([^)]*\)/i', ' ', $matches[2]) ?? '');

                return $matches[1].'transform:'.($transform === '' ? 'none' : $transform);
            },
            $style,
        ) ?? $style;
    }

    private function importantCss(string $style): string
    {
        return implode(';', array_map(
            static fn (string $declaration): string => $declaration.'!important',
            array_filter(explode(';', $style)),
        ));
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
        return $this->sanitizeCss($css, false);
    }

    private function safeBuilderCss(string $css): string
    {
        return $this->sanitizeCss($css, true);
    }

    private function sanitizeCss(string $css, bool $builder): string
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

            if (! $builder) {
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

                continue;
            }

            $isColor = (bool) preg_match('/^(?:#[\da-f]{3,8}|(?:rgb|rgba|hsl|hsla)\([\d\s.,%+-]+\)|[a-z]{3,20})$/i', $value);
            $isLength = $this->safeCssLength($value);
            $isSpacing = $this->safeCssSpacing($value);

            if (in_array($property, ['color', 'background-color'], true) && $isColor) {
                $safe[] = "{$property}:{$value}";
            } elseif (in_array($property, ['padding', 'border-radius', 'margin'], true) && $isSpacing) {
                $safe[] = "{$property}:{$value}";
            } elseif (in_array($property, [
                'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
                'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
                'font-size', 'width', 'height', 'min-width', 'max-width',
                'min-height', 'max-height', 'gap', 'letter-spacing',
            ], true) && $isLength) {
                $safe[] = "{$property}:{$value}";
            } elseif (in_array($property, ['top', 'right', 'bottom', 'left'], true)
                && preg_match('/^-?(?:0|(?:\d+(?:\.\d+)?|\.\d+)(?:px|rem|em|%|vw|vh))$/i', $value)) {
                $safe[] = "{$property}:{$value}";
            } elseif ($property === 'font-family' && preg_match('/^[\w\s,"\'-]{1,100}$/', $value)) {
                $safe[] = "{$property}:{$value}";
            } elseif ($property === 'font-weight' && preg_match('/^(?:normal|bold|[1-9]00)$/i', $value)) {
                $safe[] = "{$property}:{$value}";
            } elseif ($property === 'line-height' && preg_match('/^(?:normal|\d+(?:\.\d+)?(?:px|rem|em|%)?)$/i', $value)) {
                $safe[] = "{$property}:{$value}";
            } elseif ($property === 'text-align' && in_array($value, ['left', 'right', 'center', 'justify', 'start', 'end'], true)) {
                $safe[] = "{$property}:{$value}";
            } elseif ($property === 'text-decoration' && in_array($value, ['none', 'underline', 'overline', 'line-through'], true)) {
                $safe[] = "{$property}:{$value}";
            } elseif ($property === 'border' && preg_match('/^(?:none|\d+(?:\.\d+)?px\s+(?:solid|dashed|dotted)\s+(?:#[\da-f]{3,8}|[a-z]{3,20}|rgba?\([\d\s.,%+-]+\)))$/i', $value)) {
                $safe[] = "{$property}:{$value}";
            } elseif ($property === 'box-shadow' && preg_match('/^(?:none|(?:\d+(?:\.\d+)?px\s+){2,4}(?:#[\da-f]{3,8}|rgba?\([\d\s.,%+-]+\)))$/i', $value)) {
                $safe[] = "{$property}:{$value}";
            } elseif ($property === 'opacity' && preg_match('/^(?:0|1|0?\.\d+)$/', $value)) {
                $safe[] = "{$property}:{$value}";
            } elseif ($property === 'z-index' && preg_match('/^-?\d{1,5}$/', $value) && abs((int) $value) <= 10000) {
                $safe[] = "{$property}:{$value}";
            } elseif ($property === 'display' && in_array($value, ['block', 'inline', 'inline-block', 'flex', 'inline-flex', 'grid', 'none'], true)) {
                $safe[] = "{$property}:{$value}";
            } elseif ($property === 'position' && in_array($value, ['static', 'relative', 'absolute', 'sticky'], true)) {
                $safe[] = "{$property}:{$value}";
            } elseif ($property === 'overflow' && in_array($value, ['visible', 'hidden', 'clip', 'scroll', 'auto'], true)) {
                $safe[] = "{$property}:{$value}";
            } elseif (in_array($property, ['align-items', 'align-self', 'justify-items', 'justify-self'], true)
                && in_array($value, [
                    'auto', 'normal', 'stretch', 'start', 'end', 'center', 'left', 'right',
                    'flex-start', 'flex-end', 'self-start', 'self-end', 'baseline',
                ], true)) {
                $safe[] = "{$property}:{$value}";
            } elseif ($property === 'justify-content'
                && in_array($value, ['start', 'end', 'center', 'space-between', 'space-around', 'space-evenly', 'flex-start', 'flex-end'], true)) {
                $safe[] = "{$property}:{$value}";
            } elseif ($property === 'flex-direction' && in_array($value, ['row', 'row-reverse', 'column', 'column-reverse'], true)) {
                $safe[] = "{$property}:{$value}";
            } elseif ($property === 'flex-wrap' && in_array($value, ['nowrap', 'wrap', 'wrap-reverse'], true)) {
                $safe[] = "{$property}:{$value}";
            } elseif ($property === 'grid-auto-flow' && in_array($value, ['row', 'column', 'dense', 'row dense', 'column dense'], true)) {
                $safe[] = "{$property}:{$value}";
            } elseif ($property === 'grid-template-columns' && $this->safeGridTemplateColumns($value)) {
                $safe[] = "{$property}:{$value}";
            } elseif ($property === 'perspective' && preg_match('/^[1-9]\d{0,3}(?:\.\d+)?px$/i', $value)) {
                $safe[] = "{$property}:{$value}";
            } elseif ($property === 'transform' && $this->safeTransform($value)) {
                $safe[] = "{$property}:{$value}";
            }
        }

        return implode(';', $safe);
    }

    private function safeCssLength(string $value): bool
    {
        $length = '(?:0|(?:\d+(?:\.\d+)?|\.\d+)(?:px|rem|em|%|vw|vh|ch|fr))';
        if (preg_match('/^(?:auto|fit-content|max-content|min-content|'.$length.')$/i', $value)) {
            return true;
        }

        return (bool) preg_match(
            '/^clamp\(\s*'.$length.'\s*,\s*'.$length.'\s*,\s*'.$length.'\s*\)$/i',
            $value,
        );
    }

    private function safeCssSpacing(string $value): bool
    {
        $parts = preg_split('/\s+(?![^()]*\))/', trim($value)) ?: [];

        return count($parts) <= 4 && $parts !== []
            && collect($parts)->every(fn (string $part): bool => $this->safeCssLength($part));
    }

    private function safeGridTemplateColumns(string $value): bool
    {
        if (preg_match('/^(?:repeat\(\s*(?:[1-9]|1[0-2])\s*,\s*minmax\(0\s*,\s*1fr\)\s*\)|(?:minmax\(0\s*,\s*1fr\)\s*){1,12})$/i', $value)) {
            return true;
        }

        $columns = preg_split('/\s+/', $value) ?: [];

        return count($columns) > 0 && count($columns) <= 12
            && collect($columns)->every(
                static fn (string $column): bool => preg_match('/^(?:\d+(?:\.\d+)?|\.\d+)%$/', $column) === 1
                    && (float) $column > 0
                    && (float) $column <= 100,
            );
    }

    private function safeTransform(string $value): bool
    {
        if (strtolower($value) === 'none') {
            return true;
        }

        $transforms = preg_split('/\s+/', $value) ?: [];

        return $transforms !== [] && collect($transforms)->every(
            static fn (string $transform): bool => preg_match(
                '/^(?:perspective\([1-9]\d{0,3}(?:\.\d+)?px\)|(?:rotate|rotateX|rotateY|rotateZ|skewX|skewY)\(-?(?:\d+(?:\.\d+)?|\.\d+)deg\)|translateZ\(-?(?:\d+(?:\.\d+)?|\.\d+)px\)|scale\((?:0\.98|1\.05)\)|translateY\(-4px\))$/i',
                $transform,
            ) === 1,
        );
    }

    private function cssNumber(float $value): string
    {
        return rtrim(rtrim(sprintf('%.2F', $value), '0'), '.');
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
