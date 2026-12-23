<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WebsiteCustomCodeRenderingTest extends TestCase
{
    #[Test]
    public function it_renders_page_custom_code_inside_a_sandboxed_frame(): void
    {
        $html = view('websites.partials.custom-code', [
            'customCode' => [
                'html' => '<section>Published content</section>',
                'css' => 'section{color:green}',
                'javascript' => 'document.body.dataset.ready = "true";',
            ],
        ])->render();

        $this->assertStringContainsString('class="website-public-custom-code"', $html);
        $this->assertStringContainsString('sandbox="allow-scripts"', $html);
        $this->assertStringContainsString('&lt;section&gt;Published content&lt;/section&gt;', $html);
        $this->assertStringContainsString('section{color:green}', $html);
        $this->assertStringContainsString('&lt;script&gt;document.body.dataset.ready', $html);
    }
}
