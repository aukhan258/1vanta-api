<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Website;
use App\Services\WebsiteContentToolsService;
use App\Services\WebsiteResolverService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class WebsiteContentToolsController extends Controller
{
    public function __construct(
        private WebsiteContentToolsService $contentTools,
        private WebsiteResolverService $resolver,
    ) {}

    public function sitemap(Website $website): JsonResponse
    {
        Gate::authorize('view', $website);

        return response()->json($this->contentTools->sitemap($website));
    }

    public function llmsTxt(Website $website): JsonResponse
    {
        Gate::authorize('view', $website);

        return response()->json($this->contentTools->llmsTxt($website));
    }

    public function publicSitemap(Request $request): Response
    {
        $validated = $request->validate([
            'host' => ['required', 'string', 'max:253', 'regex:/\A[a-zA-Z0-9.-]+\z/'],
        ]);

        return $this->sitemapForHost($validated['host']);
    }

    public function hostSitemap(Request $request): Response
    {
        return $this->sitemapForHost($request->getHost());
    }

    public function publicLlmsTxt(Request $request): Response
    {
        $validated = $request->validate([
            'host' => ['required', 'string', 'max:253', 'regex:/\A[a-zA-Z0-9.-]+\z/'],
        ]);

        return $this->llmsTxtForHost($validated['host']);
    }

    public function hostLlmsTxt(Request $request): Response
    {
        return $this->llmsTxtForHost($request->getHost());
    }

    private function sitemapForHost(string $host): Response
    {
        $website = $this->publicWebsite($host);

        return response($this->contentTools->sitemapXml($website), 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }

    private function llmsTxtForHost(string $host): Response
    {
        $website = $this->publicWebsite($host);

        return response($this->contentTools->llmsText($website), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }

    private function publicWebsite(string $host): Website
    {
        abort_unless(preg_match('/\A[a-zA-Z0-9.-]+\z/', $host), 404, 'Website not found.');
        $host = strtolower(rtrim($host, '.'));
        $website = $this->resolver->resolveWebsite($host)['website'];

        abort_unless($website, 404, 'Website not found.');

        return $website;
    }
}
