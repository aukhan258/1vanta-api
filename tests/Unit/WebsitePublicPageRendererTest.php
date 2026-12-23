<?php

namespace Tests\Unit;

use App\Services\WebsitePublicPageRenderer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class WebsitePublicPageRendererTest extends TestCase
{
    #[Test]
    public function it_normalizes_version_two_elements_with_optional_fields(): void
    {
        $renderer = new WebsitePublicPageRenderer;
        $elements = $renderer->elements(json_encode([
            'version' => 2,
            'elements' => [[
                'id' => 'heading-1',
                'type' => 'heading',
            ], [
                'id' => 'text-1',
                'type' => 'text',
                'body' => 'Safe public text',
                'customCss' => 'color:#123456;position:absolute',
            ]],
        ], JSON_THROW_ON_ERROR));

        $this->assertCount(2, $elements);
        $this->assertSame('heading', $elements[0]['type']);
        $this->assertSame('text', $elements[1]['type']);
        $this->assertSame('Safe public text', $elements[1]['body']);
        $this->assertSame('color:#123456', $elements[1]['safeStyle']);
    }

    #[Test]
    public function it_normalizes_legacy_sections_and_plain_text(): void
    {
        $renderer = new WebsitePublicPageRenderer;
        $sectionElements = $renderer->elements(json_encode([
            'version' => 1,
            'sections' => [[
                'id' => 'hero-1',
                'type' => 'hero',
                'heading' => 'Welcome',
                'body' => 'Hello',
                'imageUrl' => '',
                'imageAlt' => '',
                'buttonText' => 'Learn more',
                'buttonUrl' => '/about',
                'items' => [],
            ]],
        ], JSON_THROW_ON_ERROR));
        $legacyText = $renderer->elements('Plain text content');

        $this->assertSame('legacySection', $sectionElements[0]['type']);
        $this->assertSame('Welcome', $sectionElements[0]['legacySection']['heading']);
        $this->assertSame('legacySection', $legacyText[0]['type']);
        $this->assertSame('Plain text content', $legacyText[0]['legacySection']['body']);
    }

    #[Test]
    public function it_rejects_non_http_links_and_normalizes_item_urls(): void
    {
        $renderer = new WebsitePublicPageRenderer;
        $elements = $renderer->elements(json_encode([
            'version' => 2,
            'elements' => [[
                'id' => 'features-1',
                'type' => 'features',
                'body' => 'Features',
                'items' => ['Safe'],
                'itemBackgroundImageUrls' => ['javascript:alert(1)', 'https://example.com/image.jpg'],
            ]],
        ], JSON_THROW_ON_ERROR));

        $this->assertNull($elements[0]['itemBackgroundImageUrls'][0]);
        $this->assertSame('https://example.com/image.jpg', $elements[0]['itemBackgroundImageUrls'][1]);
    }

    #[Test]
    public function it_normalizes_twelve_column_builder_rows_and_styles(): void
    {
        $renderer = new WebsitePublicPageRenderer;
        $elements = $renderer->elements(json_encode([
            'version' => 3,
            'elements' => [[
                'id' => 'section-1',
                'type' => 'container',
                'customCss' => 'margin: 0px; padding: 10px; background-color: transparent',
                'children' => [[
                    'id' => 'content-1',
                    'type' => 'container',
                    'customCss' => 'padding: 0px',
                    'children' => [[
                        'id' => 'row-1',
                        'type' => 'container',
                        'direction' => 'row',
                        'columns' => 12,
                        'columnWidths' => array_fill(0, 12, 100 / 12),
                        'tabletCss' => 'grid-template-columns:repeat(12, minmax(0, 1fr))',
                        'children' => [],
                    ]],
                ]],
            ]],
        ], JSON_THROW_ON_ERROR));

        $this->assertCount(1, $elements);
        $this->assertStringContainsString('background-color:transparent', $elements[0]['safeStyle']);
        $this->assertSame(12, $elements[0]['children'][0]['children'][0]['columns']);
        $this->assertSame(
            'grid-template-columns:repeat(12, minmax(0, 1fr))',
            $elements[0]['children'][0]['children'][0]['tabletStyle'],
        );
    }

    #[Test]
    public function it_returns_page_level_custom_code_for_public_rendering(): void
    {
        $renderer = new WebsitePublicPageRenderer;
        $customCode = $renderer->customCode(json_encode([
            'version' => 3,
            'elements' => [],
            'customCode' => [
                'html' => '<section>Published content</section>',
                'css' => 'section{color:green}',
                'javascript' => 'document.body.dataset.ready = "true";',
            ],
        ], JSON_THROW_ON_ERROR));

        $this->assertSame([
            'html' => '<section>Published content</section>',
            'css' => 'section{color:green}',
            'javascript' => 'document.body.dataset.ready = "true";',
        ], $customCode);
    }

    #[Test]
    public function it_recovers_legacy_stylesheets_from_element_css_for_page_snippets(): void
    {
        $renderer = new WebsitePublicPageRenderer;
        $stylesheet = '.hero { color: green; }';
        $customCode = $renderer->customCode(json_encode([
            'version' => 3,
            'elements' => [[
                'id' => 'html-1',
                'type' => 'htmlElement',
                'customCss' => $stylesheet,
            ], [
                'id' => 'text-1',
                'type' => 'text',
                'customCss' => 'color: red;',
            ]],
            'customCode' => [
                'html' => '<section class="hero">Published content</section>',
                'css' => '',
                'javascript' => '',
            ],
        ], JSON_THROW_ON_ERROR));

        $this->assertSame($stylesheet, $customCode['css']);
    }

    #[Test]
    public function it_prefers_explicit_page_css_over_legacy_element_stylesheets(): void
    {
        $renderer = new WebsitePublicPageRenderer;
        $customCode = $renderer->customCode(json_encode([
            'version' => 3,
            'elements' => [[
                'id' => 'html-1',
                'type' => 'htmlElement',
                'customCss' => '.legacy { color: red; }',
            ]],
            'customCode' => [
                'html' => '<section class="current">Published content</section>',
                'css' => '.current { color: green; }',
                'javascript' => '',
            ],
        ], JSON_THROW_ON_ERROR));

        $this->assertSame('.current { color: green; }', $customCode['css']);
    }

    #[Test]
    public function it_ignores_malformed_or_unsupported_custom_code(): void
    {
        $renderer = new WebsitePublicPageRenderer;
        $invalid = json_encode([
            'version' => 3,
            'customCode' => [
                'html' => '<p>Partial data</p>',
                'css' => [],
                'javascript' => '',
            ],
        ], JSON_THROW_ON_ERROR);

        $this->assertSame(
            ['html' => '', 'css' => '', 'javascript' => ''],
            $renderer->customCode($invalid),
        );
        $this->assertSame(
            ['html' => '', 'css' => '', 'javascript' => ''],
            $renderer->customCode('{invalid json'),
        );
    }
}
