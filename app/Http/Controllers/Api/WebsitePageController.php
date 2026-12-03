<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Website;
use App\Models\WebsitePage;
use App\Models\WebsiteTeamMember;
use App\Services\WebsiteResolverService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WebsitePageController extends Controller
{
    private const PAGE_EDITOR_ROLE_IDS = [2, 3];

    public function index(Website $website): JsonResponse
    {
        $this->authorizePageView($website);

        return response()->json([
            'pages' => $website->pages()
                ->orderBy('sort_order')
                ->orderBy('title')
                ->get(['id', 'website_id', 'title', 'slug', 'path', 'content', 'status', 'sort_order', 'seo_title', 'meta_description', 'primary_keyword', 'secondary_keywords', 'featured_image', 'created_at', 'updated_at']),
        ]);
    }

    public function store(Request $request, Website $website, WebsiteResolverService $resolver): JsonResponse
    {
        $this->authorizePageEditing($request, $website);

        $attributes = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'slug' => [
                'required',
                'string',
                'max:120',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('website_pages', 'slug')->where('website_id', $website->id),
            ],
            'path' => ['nullable', 'string', 'max:255'],
            'content' => ['nullable', 'string', 'max:100000'],
            'status' => ['nullable', 'string', 'max:20', Rule::in(['draft', 'published', 'scheduled'])],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'seo_title' => ['nullable', 'string', 'max:120'],
            'meta_description' => ['nullable', 'string', 'max:1000'],
            'primary_keyword' => ['nullable', 'string', 'max:120'],
            'secondary_keywords' => ['nullable', 'array', 'max:20'],
            'secondary_keywords.*' => ['string', 'max:120'],
            'featured_image' => ['nullable', 'string', 'max:2048'],
        ]);

        $page = $website->pages()->create($attributes);
        $resolver->clearCacheForWebsite($website);

        return response()->json(['page' => $page], 201);
    }

    public function update(Request $request, Website $website, WebsitePage $page, WebsiteResolverService $resolver): JsonResponse
    {
        abort_unless($page->website_id === $website->id, 404);
        $this->authorizePageEditing($request, $website);

        $attributes = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'slug' => [
                'required',
                'string',
                'max:120',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('website_pages', 'slug')
                    ->where('website_id', $website->id)
                    ->ignore($page->id),
            ],
            'path' => ['nullable', 'string', 'max:255'],
            'content' => ['nullable', 'string', 'max:100000'],
            'status' => ['nullable', 'string', 'max:20', Rule::in(['draft', 'published', 'scheduled'])],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'seo_title' => ['nullable', 'string', 'max:120'],
            'meta_description' => ['nullable', 'string', 'max:1000'],
            'primary_keyword' => ['nullable', 'string', 'max:120'],
            'secondary_keywords' => ['nullable', 'array', 'max:20'],
            'secondary_keywords.*' => ['string', 'max:120'],
            'featured_image' => ['nullable', 'string', 'max:2048'],
        ]);

        $resolver->clearCacheForPage($page);
        $page->update($attributes);
        $resolver->clearCacheForPage($page);

        return response()->json(['page' => $page->refresh()], 200);
    }

    public function destroy(Request $request, Website $website, WebsitePage $page, WebsiteResolverService $resolver): JsonResponse
    {
        abort_unless($page->website_id === $website->id, 404);
        $this->authorizePageEditing($request, $website);

        $resolver->clearCacheForPage($page);
        $page->delete();

        return response()->json(['message' => 'Page deleted successfully.']);
    }

    private function authorizePageView(Website $website): void
    {
        $user = auth()->user();

        if (! $user) {
            abort(401);
        }

        // System Owner can view any website's pages (read-only)
        if ((int) $user->role_id === 1) {
            return;
        }

        // Admin who owns the website can view its pages
        if ((int) $user->role_id === 2 && $website->admin_id === $user->id) {
            return;
        }

        // Team member assigned to the website can view its pages
        $isMember = WebsiteTeamMember::query()
            ->where('website_id', $website->id)
            ->where('user_id', $user->id)
            ->exists();

        if (! $isMember) {
            abort(403, 'You are not assigned to this website.');
        }
    }

    private function authorizePageEditing(Request $request, Website $website): void
    {
        abort_unless(
            in_array((int) $request->user()->role_id, self::PAGE_EDITOR_ROLE_IDS, true),
            403,
        );
    }
}
