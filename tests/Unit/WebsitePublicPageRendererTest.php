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
