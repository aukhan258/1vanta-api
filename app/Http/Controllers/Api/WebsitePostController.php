<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\WebsiteAiGenerationException;
use App\Exceptions\WebsiteAiUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\Website;
use App\Models\WebsitePost;
use App\Models\WebsitePostComment;
use App\Models\WebsitePostRevision;
use App\Models\WebsiteTeamMember;
use App\Services\WebsitePostGenerationService;
use App\Services\WebsitePostService;
use App\Services\WebsiteResolverService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WebsitePostController extends Controller
{
    private const BLOCK_TYPES = ['paragraph', 'heading', 'image', 'list', 'quote', 'separator', 'button'];

    public function __construct(private WebsitePostService $posts) {}

    public function index(Website $website): JsonResponse
    {
        $this->authorizeWebsite($website);

        return response()->json([
            'posts' => $website->posts()
                ->with(['terms', 'author'])
                ->orderByDesc('updated_at')
                ->get()
                ->map(fn (WebsitePost $post): array => $this->posts->present($post))
                ->values(),
            'terms' => $website->postTerms()
                ->orderBy('name')
                ->get(['id', 'kind', 'name', 'slug']),
        ]);
    }

    public function store(Request $request, Website $website): JsonResponse
    {
        $this->authorizeWebsite($website, true);
        $attributes = $this->validatedPost($request, $website);
        $categories = $attributes['categories'] ?? [];
        $tags = $attributes['tags'] ?? [];
        unset($attributes['categories'], $attributes['tags']);

        $post = DB::transaction(function () use ($request, $website, $attributes, $categories, $tags): WebsitePost {
            $post = $website->posts()->create([
                ...$attributes,
                'author_id' => $request->user()->id,
            ]);
            $this->posts->syncTerms($post, $website, $categories, $tags);

            return $post;
        });

        return response()->json(['post' => $this->posts->present($post->load(['terms', 'author']))], 201);
    }

    public function generateDraft(
        Request $request,
        Website $website,
        WebsitePostGenerationService $generation,
    ): JsonResponse {
        $this->authorizeWebsite($website, true);
        $input = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'excerpt' => ['sometimes', 'nullable', 'string', 'max:600'],
        ]);

        try {
            $draft = $generation->generate($website, $input['title'], $input['excerpt'] ?? '');
        } catch (WebsiteAiUnavailableException $exception) {
            return response()->json(['message' => $exception->getMessage()], 503);
        } catch (WebsiteAiGenerationException $exception) {
            return response()->json(['message' => $exception->getMessage()], 502);
        }

        return response()->json(['draft' => $draft]);
    }

    public function generateExcerpt(
        Request $request,
        Website $website,
        WebsitePostGenerationService $generation,
    ): JsonResponse {
        $this->authorizeWebsite($website, true);
        $input = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'excerpt' => ['sometimes', 'nullable', 'string', 'max:600'],
        ]);

        try {
            $excerpt = $generation->generateExcerpt($website, $input['title'], $input['excerpt'] ?? '');
        } catch (WebsiteAiUnavailableException $exception) {
            return response()->json(['message' => $exception->getMessage()], 503);
        } catch (WebsiteAiGenerationException $exception) {
            return response()->json(['message' => $exception->getMessage()], 502);
        }

        return response()->json(['excerpt' => $excerpt]);
    }

    public function generateSeoField(
        Request $request,
        Website $website,
        WebsitePostGenerationService $generation,
    ): JsonResponse {
        $this->authorizeWebsite($website, true);
        $input = $request->validate([
            'field' => ['required', Rule::in(['seo_title', 'meta_description'])],
            'title' => ['required', 'string', 'max:200'],
            'excerpt' => ['sometimes', 'nullable', 'string', 'max:600'],
            'current_value' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        try {
            $value = $generation->generateSeoField(
                $website,
                $input['field'],
                $input['title'],
                $input['excerpt'] ?? '',
                $input['current_value'] ?? '',
            );
        } catch (WebsiteAiUnavailableException $exception) {
            return response()->json(['message' => $exception->getMessage()], 503);
        } catch (WebsiteAiGenerationException $exception) {
            return response()->json(['message' => $exception->getMessage()], 502);
        }

        return response()->json(['value' => $value]);
    }

    public function show(Website $website, WebsitePost $post): JsonResponse
    {
        $this->assertPostBelongsToWebsite($website, $post);
        $this->authorizeWebsite($website);

        return response()->json(['post' => $this->posts->present($post->load(['terms', 'author']))]);
    }

    public function update(Request $request, Website $website, WebsitePost $post): JsonResponse
    {
        $this->assertPostBelongsToWebsite($website, $post);
        $this->authorizeWebsite($website, true);
        $attributes = $this->validatedPost($request, $website, $post);
        $categories = $attributes['categories'] ?? $post->terms()->where('kind', 'category')->pluck('name')->all();
        $tags = $attributes['tags'] ?? $post->terms()->where('kind', 'tag')->pluck('name')->all();
        unset($attributes['categories'], $attributes['tags']);

        $post = DB::transaction(function () use ($request, $website, $post, $attributes, $categories, $tags): WebsitePost {
            $this->recordRevision($post, $request->user()->id);
            $post->update($attributes);
            $this->posts->syncTerms($post, $website, $categories, $tags);

            return $post->refresh();
        });

        return response()->json(['post' => $this->posts->present($post->load(['terms', 'author']))]);
    }

    public function destroy(Website $website, WebsitePost $post): JsonResponse
    {
        $this->assertPostBelongsToWebsite($website, $post);
        $this->authorizeWebsite($website, true);
        $post->delete();

        return response()->json(['message' => 'Post deleted successfully.']);
    }

    public function comments(Website $website): JsonResponse
    {
        $this->authorizeWebsite($website);
        $comments = WebsitePostComment::query()
            ->whereHas('post', fn ($query) => $query->where('website_id', $website->id))
            ->with('post:id,title,slug,website_id')
            ->latest()
            ->get(['id', 'post_id', 'author_name', 'author_email', 'body', 'status', 'created_at']);

        return response()->json([
            'comments' => $comments->map(fn (WebsitePostComment $comment): array => [
                'id' => $comment->id,
                'post_id' => $comment->post_id,
                'post_title' => $comment->post?->title,
                'post_slug' => $comment->post?->slug,
                'author_name' => $comment->author_name,
                'author_email' => $comment->author_email,
                'body' => $comment->body,
                'status' => $comment->status,
                'created_at' => $comment->created_at?->toIso8601String(),
            ]),
        ]);
    }

    public function moderateComment(Request $request, Website $website, WebsitePostComment $comment): JsonResponse
    {
        $this->assertCommentBelongsToWebsite($website, $comment);
        $this->authorizeWebsite($website, true);
        $attributes = $request->validate([
            'status' => ['required', Rule::in(['pending', 'approved', 'spam'])],
        ]);
        $comment->update($attributes);

        return response()->json(['status' => $comment->status]);
    }

    public function destroyComment(Website $website, WebsitePostComment $comment): JsonResponse
    {
        $this->assertCommentBelongsToWebsite($website, $comment);
        $this->authorizeWebsite($website, true);
        $comment->delete();

        return response()->json(['message' => 'Comment deleted successfully.']);
    }

    public function revisions(Website $website, WebsitePost $post): JsonResponse
    {
        $this->assertPostBelongsToWebsite($website, $post);
        $this->authorizeWebsite($website);

        return response()->json([
            'revisions' => $post->revisions()
                ->with('user:id,firstname,lastname')
                ->latest()
                ->limit(20)
                ->get()
                ->map(fn (WebsitePostRevision $revision): array => [
                    'id' => $revision->id,
                    'user_name' => $revision->user
                        ? trim($revision->user->firstname.' '.$revision->user->lastname)
                        : null,
                    'created_at' => $revision->created_at?->toIso8601String(),
                    'snapshot' => $revision->snapshot,
                ]),
        ]);
    }

    public function restoreRevision(Request $request, Website $website, WebsitePost $post, WebsitePostRevision $revision): JsonResponse
    {
        $this->assertPostBelongsToWebsite($website, $post);
        abort_unless($revision->post_id === $post->id, 404);
        $this->authorizeWebsite($website, true);

        $snapshot = $revision->snapshot;
        if (! is_array($snapshot)) {
            throw ValidationException::withMessages(['revision' => 'This revision is invalid.']);
        }
        if ($website->posts()
            ->where('slug', $snapshot['slug'] ?? '')
            ->where('id', '<>', $post->id)
            ->exists()) {
            throw ValidationException::withMessages([
                'revision' => 'This revision’s URL slug is now used by another post.',
            ]);
        }

        $post = DB::transaction(function () use ($request, $website, $post, $snapshot): WebsitePost {
            $this->recordRevision($post, $request->user()->id);
            $attributes = collect($snapshot)->only([
                'title',
                'slug',
                'excerpt',
                'content',
                'layout',
                'featured_image',
                'seo_title',
                'meta_description',
                'allow_comments',
            ])->all();
            $attributes['layout'] = $this->posts->normalizeLayout($snapshot['layout'] ?? null);
            $post->update($attributes);
            $this->posts->syncTerms(
                $post,
                $website,
                $snapshot['categories'] ?? [],
                $snapshot['tags'] ?? [],
            );

            return $post->refresh();
        });

        return response()->json(['post' => $this->posts->present($post->load(['terms', 'author']))]);
    }

    public function storePublicComment(
        Request $request,
        string $slug,
        WebsiteResolverService $resolver,
    ): JsonResponse {
        $attributes = $request->validate([
            'host' => ['nullable', 'required_without:website_id', 'string', 'max:253'],
            'website_id' => ['nullable', 'required_without:host', 'integer', 'exists:websites,id'],
            'author_name' => ['required', 'string', 'max:120'],
            'author_email' => ['required', 'email', 'max:254'],
            'body' => ['required', 'string', 'max:5000'],
        ]);
        $website = isset($attributes['website_id'])
            ? Website::query()->find($attributes['website_id'])
            : $resolver->resolveWebsite($attributes['host'])['website'];
        abort_unless($website && $website->status === 'active', 404);

        $post = $website->posts()
            ->published()
            ->where('slug', $slug)
            ->firstOrFail();
        abort_unless($post->allow_comments, 403, 'Comments are closed for this post.');

        $post->comments()->create([
            'author_name' => trim($attributes['author_name']),
            'author_email' => trim($attributes['author_email']),
            'body' => trim($attributes['body']),
            'status' => 'pending',
        ]);

        return response()->json([
            'message' => 'Your comment was submitted and is waiting for approval.',
        ], 201);
    }

    /**
     * Resolve public blog URLs as part of the existing host/path resolver.
     *
     * @return array<string, mixed>|null
     */
    public function resolvePublicPath(Website $website, string $path, int $page = 1): ?array
    {
        return $this->posts->resolvePublicPath($website, $path, $page);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedPost(Request $request, Website $website, ?WebsitePost $post = null): array
    {
        $slugRule = Rule::unique('website_posts', 'slug')->where('website_id', $website->id);
        if ($post) {
            $slugRule->ignore($post->id);
        }

        $attributes = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'slug' => ['required', 'string', 'max:160', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slugRule],
            'excerpt' => ['nullable', 'string', 'max:600'],
            'content' => ['required', 'array', 'max:100'],
            'content.*' => ['required', 'array:id,type,text,level,src,alt,caption,items,ordered,url,label'],
            'content.*.id' => ['required', 'string', 'max:64', 'distinct'],
            'content.*.type' => ['required', Rule::in(self::BLOCK_TYPES)],
            'content.*.text' => ['nullable', 'string', 'max:20000'],
            'content.*.level' => ['nullable', 'integer', Rule::in([1, 2, 3, 4, 5, 6])],
            'content.*.src' => ['nullable', 'string', 'max:2048'],
            'content.*.alt' => ['nullable', 'string', 'max:300'],
            'content.*.caption' => ['nullable', 'string', 'max:500'],
            'content.*.items' => ['nullable', 'array', 'max:100'],
            'content.*.items.*' => ['string', 'max:2000'],
            'content.*.ordered' => ['nullable', 'boolean'],
            'content.*.url' => ['nullable', 'string', 'max:2048'],
            'content.*.label' => ['nullable', 'string', 'max:120'],
            'layout' => ['sometimes', 'array:content_width,sidebar_enabled,sidebar_sections,sidebar_width,hero_background_image,hero_background_color,hero_text_color,hero_overlay_color,hero_overlay_opacity,hero_vertical_padding'],
            'layout.content_width' => ['required_with:layout', Rule::in(['container', 'fluid'])],
            'layout.sidebar_enabled' => ['required_with:layout', 'boolean'],
            'layout.sidebar_sections' => ['required_with:layout', 'array', 'max:3'],
            'layout.sidebar_sections.*' => ['string', Rule::in(['metadata', 'categories', 'tags']), 'distinct'],
            'layout.sidebar_width' => ['required_with:layout', 'integer', 'between:220,420'],
            'layout.hero_background_image' => ['nullable', 'string', 'max:2048'],
            'layout.hero_background_color' => ['nullable', 'string', 'regex:/\A#(?:[0-9a-fA-F]{3}){1,2}\z/'],
            'layout.hero_text_color' => ['nullable', 'string', 'regex:/\A#(?:[0-9a-fA-F]{3}){1,2}\z/'],
            'layout.hero_overlay_color' => ['nullable', 'string', 'regex:/\A#(?:[0-9a-fA-F]{3}){1,2}\z/'],
            'layout.hero_overlay_opacity' => ['nullable', 'integer', 'between:0,100'],
            'layout.hero_vertical_padding' => ['nullable', 'integer', 'between:16,160'],
            'status' => ['required', Rule::in(['draft', 'published', 'scheduled'])],
            'scheduled_at' => ['nullable', 'required_if:status,scheduled', 'date_format:Y-m-d\TH:i'],
            'featured_image' => ['nullable', 'string', 'max:2048'],
            'allow_comments' => ['required', 'boolean'],
            'seo_title' => ['nullable', 'string', 'max:200'],
            'meta_description' => ['nullable', 'string', 'max:1000'],
            'categories' => ['sometimes', 'array', 'max:20'],
            'categories.*' => ['string', 'max:120'],
            'tags' => ['sometimes', 'array', 'max:20'],
            'tags.*' => ['string', 'max:120'],
        ]);

        $attributes['content'] = $this->posts->sanitizeRichTextBlocks($attributes['content']);
        $this->validateBlockData($attributes['content']);
        $status = $attributes['status'];
        $scheduledAt = $status === 'scheduled'
            ? $this->scheduledAt($attributes['scheduled_at'], $website)
            : null;
        if ($scheduledAt && $scheduledAt->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages([
                'scheduled_at' => 'Choose a future date and time in the website’s timezone.',
            ]);
        }

        $attributes['scheduled_at'] = $scheduledAt;
        $attributes['published_at'] = $status === 'published'
            ? ($post?->status === 'published' && $post->published_at ? $post->published_at : now())
            : null;
        $attributes['featured_image'] = $this->safeMediaUrl($attributes['featured_image'] ?? null)
            ? ($attributes['featured_image'] ?? null)
            : null;
        $attributes['layout'] = $this->posts->normalizeLayout($attributes['layout'] ?? $post?->layout);

        return $attributes;
    }

    private function scheduledAt(string $value, Website $website): CarbonImmutable
    {
        $timezone = $website->timezone ?: config('app.timezone', 'UTC');

        try {
            return CarbonImmutable::createFromFormat('Y-m-d\TH:i', $value, $timezone)->utc();
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'scheduled_at' => 'Choose a valid date and time in the website’s timezone.',
            ]);
        }
    }

    private function validateBlockData(array $blocks): void
    {
        foreach ($blocks as $index => $block) {
            $type = $block['type'];
            if (in_array($type, ['paragraph', 'heading', 'quote'], true)
                && trim((string) ($block['text'] ?? '')) === '') {
                throw ValidationException::withMessages([
                    "content.{$index}.text" => 'Enter text for this block.',
                ]);
            }
            if ($type === 'image' && ! $this->safeMediaUrl($block['src'] ?? null)) {
                throw ValidationException::withMessages([
                    "content.{$index}.src" => 'Enter a valid HTTP(S) or local image URL.',
                ]);
            }
            if ($type === 'list' && empty(array_filter($block['items'] ?? [], 'strlen'))) {
                throw ValidationException::withMessages([
                    "content.{$index}.items" => 'Add at least one list item.',
                ]);
            }
            if ($type === 'button'
                && (trim((string) ($block['label'] ?? '')) === ''
                    || ! $this->safeLinkUrl($block['url'] ?? null))) {
                throw ValidationException::withMessages([
                    "content.{$index}.url" => 'Add button text and a valid HTTP(S) or local link.',
                ]);
            }
        }
    }

    private function safeMediaUrl(mixed $value): bool
    {
        return is_string($value)
            && (filter_var($value, FILTER_VALIDATE_URL) !== false
                && in_array(parse_url($value, PHP_URL_SCHEME), ['http', 'https'], true)
                || str_starts_with($value, '/')
                    && ! str_starts_with($value, '//')
                    && ! preg_match('/[\r\n]/', $value));
    }

    private function safeLinkUrl(mixed $value): bool
    {
        return $this->safeMediaUrl($value);
    }

    private function recordRevision(WebsitePost $post, int|string|null $userId): void
    {
        $post->revisions()->create([
            'user_id' => $userId,
            'snapshot' => $this->posts->revisionSnapshot($post),
        ]);

        $retainedIds = $post->revisions()
            ->latest('id')
            ->limit(20)
            ->pluck('id');
        $post->revisions()->whereNotIn('id', $retainedIds)->delete();
    }

    private function assertPostBelongsToWebsite(Website $website, WebsitePost $post): void
    {
        abort_unless($post->website_id === $website->id, 404);
    }

    private function assertCommentBelongsToWebsite(Website $website, WebsitePostComment $comment): void
    {
        abort_unless($comment->post()->where('website_id', $website->id)->exists(), 404);
    }

    private function authorizeWebsite(Website $website, bool $write = false): void
    {
        Gate::authorize('view', $website);
        if (! $write) {
            return;
        }

        $user = auth()->user();
        if (
            $user
            && (int) $user->role_id === 2
            && $website->admin_id === $user->id
        ) {
            return;
        }

        $membership = $user
            ? WebsiteTeamMember::query()
                ->where('website_id', $website->id)
                ->where('user_id', $user->id)
                ->first()
            : null;
        abort_unless(
            (int) $user?->role_id === 3 && $membership?->hasPermission('pages:edit'),
            403,
        );
    }
}
