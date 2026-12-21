<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Website;
use App\Models\WebsiteTeamMember;
use App\Services\WebsiteCreationService;
use App\Services\WebsiteDesignService;
use App\Services\WebsitePostService;
use App\Services\WebsiteResolverService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WebsiteController extends Controller
{
    private const ADMIN_ROLE_ID = 2;

    public function __construct(
        private WebsiteResolverService $resolver,
        private WebsiteCreationService $creation,
        private WebsiteDesignService $design,
        private WebsitePostService $posts,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = auth()->user();

        $query = Website::query()->latest();

        // System Owner sees all websites; Admin sees only their own
        if ($user && (int) $user->role_id === self::ADMIN_ROLE_ID) {
            $query->where('admin_id', $user->id);
        }

        $websites = $query->get([
            'id',
            'admin_id',
            'name',
            'domain',
            'url',
            'category',
            'status',
            'creation_status',
            'creation_started_at',
            'creation_ends_at',
            'created_at',
        ]);

        $websites->transform(
            fn (Website $website): Website => $this->temporaryPreviewUrl(
                $this->creation->completeIfExpired($website),
                $request,
            ),
        );

        return response()->json(['websites' => $websites]);
    }

    public function resolve(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'host' => ['required', 'string', 'max:253'],
            'path' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $host = strtolower(rtrim($validated['host'], '.'));
        $path = rtrim($validated['path'] ?? '/', '/') ?: '/';

        $result = $this->resolver->resolveWebsite($host);

        if (! $result['website']) {
            return response()->json(['website' => null, 'page' => null]);
        }

        $website = $result['website'];
        $blog = $this->posts->resolvePublicPath($website, $path, (int) ($validated['page'] ?? 1));
        if ($blog !== null) {
            return response()->json([
                'website' => $result['config'],
                'page' => null,
                'sections' => [],
                'layout' => $result['layout'],
                'blog' => $blog,
            ]);
        }

        $pageResult = $this->resolver->resolvePage($website, $path);

        return response()->json([
            'website' => $result['config'],
            'page' => $pageResult['page'],
            'sections' => $pageResult['sections'],
            'layout' => $result['layout'],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless((int) $request->user()->role_id === self::ADMIN_ROLE_ID, 403);

        $attributes = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'url' => ['required', 'url:http,https', 'max:2048'],
            'domain' => ['nullable', 'string', 'max:253', 'unique:websites,domain'],
            'category' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'language' => ['nullable', 'string', 'max:10'],
            'timezone' => ['nullable', 'string', 'max:80'],
            'settings' => ['nullable', 'array'],
        ]);

        $attributes['admin_id'] = $request->user()->id;
        $isTemporaryWebsite = $this->isTemporaryWebsiteUrl($attributes['url']);
        if (app()->isProduction()) {
            $attributes['url'] = rtrim($request->getSchemeAndHttpHost(), '/');
        }

        $website = $this->creation->create($attributes);
        if (app()->isProduction() || $isTemporaryWebsite) {
            $website->update(['url' => $this->previewUrl($website, $request)]);
        }

        return response()->json(['website' => $website], 201);
    }

    public function show(Request $request, Website $website): JsonResponse
    {
        $this->authorizeWebsiteAccess($website);

        $website = $this->temporaryPreviewUrl($website, $request);

        return response()->json(['website' => $website]);
    }

    private function temporaryPreviewUrl(Website $website, Request $request): Website
    {
        if (
            $this->isTemporaryWebsiteUrl((string) $website->url)
            || $this->isLegacyPreviewUrl($website)
        ) {
            $website->url = $this->previewUrl($website, $request);
        }

        return $website;
    }

    private function isLegacyPreviewUrl(Website $website): bool
    {
        $path = parse_url((string) $website->url, PHP_URL_PATH);

        return is_string($path)
            && preg_match('/\A\/preview\/'.preg_quote((string) $website->id, '/').'\/?\z/', $path) === 1;
    }

    private function isTemporaryWebsiteUrl(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && ($host === 'localhost' || str_ends_with($host, '.localhost'));
    }

    private function previewUrl(Website $website, Request $request): string
    {
        $previewHost = strtolower(trim((string) config('services.website.preview_host'), '.'));
        if ($previewHost !== '' && preg_match('/\A[a-z0-9.-]+\z/', $previewHost) === 1) {
            $scheme = $request->isSecure() ? 'https' : 'http';
            $slug = substr(Str::slug($website->name), 0, 40);
            $slug = rtrim($slug, '-') ?: 'site';

            return $scheme.'://'.$slug.'-'.$website->id.'.'.$previewHost;
        }

        return rtrim($request->getSchemeAndHttpHost(), '/').'/preview/'.$website->id;
    }

    public function creationStatus(Website $website): JsonResponse
    {
        $this->authorizeWebsiteAccess($website);

        return response()->json($this->creation->status($website));
    }

    public function design(Website $website): JsonResponse
    {
        $this->authorizeWebsiteAccess($website);

        return response()->json([
            'design' => $this->design->resolve($website),
            'options' => $this->design->options(),
        ]);
    }

    public function updateDesign(Request $request, Website $website): JsonResponse
    {
        $user = $request->user();
        $isWebsiteAdmin = (int) $user->role_id === self::ADMIN_ROLE_ID
            && $website->admin_id === $user->id;
        $isAssignedMember = (int) $user->role_id === 3
            && WebsiteTeamMember::query()
                ->where('website_id', $website->id)
                ->where('user_id', $user->id)
                ->exists();

        abort_unless($isWebsiteAdmin || $isAssignedMember, 403);

        $attributes = $request->validate([
            'theme_preset_id' => ['sometimes', 'nullable', 'integer', 'exists:theme_presets,id,is_active,1'],
            'header_template_id' => ['sometimes', 'nullable', 'integer', 'exists:header_templates,id,is_active,1'],
            'footer_template_id' => ['sometimes', 'nullable', 'integer', 'exists:footer_templates,id,is_active,1'],
            'color_overrides' => [
                'sometimes',
                'array:primaryColor,secondaryColor,accentColor,backgroundColor,surfaceColor,textColor,headingColor,linkColor,buttonColor',
            ],
            'color_overrides.*' => [
                'nullable',
                'string',
                'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/',
            ],
            'header_overrides' => [
                'sometimes',
                'array:backgroundColor,textColor,linkColor,buttonColor,buttonTextColor,logoUrl,showLogo,logoWidth,logoHeight,logoMargin,logoPadding',
            ],
            'header_overrides.backgroundColor' => [
                'nullable',
                'string',
                'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/',
            ],
            'header_overrides.textColor' => ['nullable', 'string', 'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/'],
            'header_overrides.linkColor' => ['nullable', 'string', 'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/'],
            'header_overrides.buttonColor' => ['nullable', 'string', 'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/'],
            'header_overrides.buttonTextColor' => ['nullable', 'string', 'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/'],
            'header_overrides.logoUrl' => ['nullable', 'url:http,https', 'max:2048'],
            'header_overrides.showLogo' => ['sometimes', 'boolean'],
            'header_overrides.logoWidth' => ['sometimes', 'integer', 'min:1', 'max:512'],
            'header_overrides.logoHeight' => ['sometimes', 'integer', 'min:1', 'max:512'],
            'header_overrides.logoMargin' => ['sometimes', 'array:top,right,bottom,left'],
            'header_overrides.logoMargin.*' => ['integer', 'min:0', 'max:100'],
            'header_overrides.logoPadding' => ['sometimes', 'array:top,right,bottom,left'],
            'header_overrides.logoPadding.*' => ['integer', 'min:0', 'max:100'],
            'footer_overrides' => [
                'sometimes',
                'array:backgroundColor,textColor,linkColor,logoSection,navigationSections,contactSection,socialSection,showLogo,logoUrl,logoWidth,logoHeight,logoMargin,logoPadding,description,contactEmail,contactWhatsApp,contactPhone,contactAddress,socialLinks,copyrightTemplate,showPoweredBy',
            ],
            'footer_overrides.backgroundColor' => [
                'nullable',
                'string',
                'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/',
            ],
            'footer_overrides.textColor' => ['nullable', 'string', 'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/'],
            'footer_overrides.linkColor' => ['nullable', 'string', 'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/'],
            'footer_overrides.logoSection' => ['sometimes', 'boolean'],
            'footer_overrides.navigationSections' => ['sometimes', 'boolean'],
            'footer_overrides.contactSection' => ['sometimes', 'boolean'],
            'footer_overrides.socialSection' => ['sometimes', 'boolean'],
            'footer_overrides.showLogo' => ['sometimes', 'boolean'],
            'footer_overrides.logoUrl' => ['nullable', 'url:http,https', 'max:2048'],
            'footer_overrides.logoWidth' => ['sometimes', 'integer', 'min:1', 'max:512'],
            'footer_overrides.logoHeight' => ['sometimes', 'integer', 'min:1', 'max:512'],
            'footer_overrides.logoMargin' => ['sometimes', 'array:top,right,bottom,left'],
            'footer_overrides.logoMargin.*' => ['integer', 'min:0', 'max:100'],
            'footer_overrides.logoPadding' => ['sometimes', 'array:top,right,bottom,left'],
            'footer_overrides.logoPadding.*' => ['integer', 'min:0', 'max:100'],
            'footer_overrides.description' => ['nullable', 'string', 'max:500'],
            'footer_overrides.contactEmail' => ['nullable', 'email', 'max:254'],
            'footer_overrides.contactWhatsApp' => ['nullable', 'string', 'max:40'],
            'footer_overrides.contactPhone' => ['nullable', 'string', 'max:40'],
            'footer_overrides.contactAddress' => ['nullable', 'string', 'max:300'],
            'footer_overrides.socialLinks' => ['sometimes', 'array:facebook,instagram,linkedin,youtube,tiktok'],
            'footer_overrides.socialLinks.*' => ['nullable', 'url:http,https', 'max:2048'],
            'footer_overrides.copyrightTemplate' => ['nullable', 'string', 'max:240'],
            'footer_overrides.showPoweredBy' => ['sometimes', 'boolean'],
            'header_menu' => ['sometimes', 'array', 'max:30'],
            'header_menu.*' => ['required', 'array:page_id,label'],
            'header_menu.*.page_id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('website_pages', 'id')->where(
                    fn ($query) => $query
                        ->where('website_id', $website->id)
                        ->where('status', 'published'),
                ),
            ],
            'header_menu.*.label' => ['required', 'string', 'max:80'],
            'footer_menu' => ['sometimes', 'array', 'max:30'],
            'footer_menu.*' => ['required', 'array:page_id,label'],
            'footer_menu.*.page_id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('website_pages', 'id')->where(
                    fn ($query) => $query
                        ->where('website_id', $website->id)
                        ->where('status', 'published'),
                ),
            ],
            'footer_menu.*.label' => ['required', 'string', 'max:80'],
            'single_post_template' => ['sometimes', 'array:sections,title_banner'],
            'single_post_template.sections' => ['sometimes', 'array', 'min:2', 'max:9'],
            'single_post_template.sections.*' => [
                'required',
                'string',
                'distinct',
                Rule::in([
                    'title',
                    'metadata',
                    'excerpt',
                    'categories',
                    'content',
                    'tags',
                    'comments',
                    'comment_form',
                    'back_link',
                ]),
            ],
            'single_post_template.title_banner' => [
                'sometimes',
                'array:background_color,text_color,vertical_padding,background_image,overlay_color,overlay_opacity',
            ],
            'single_post_template.title_banner.background_color' => [
                'sometimes',
                'string',
                'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/',
            ],
            'single_post_template.title_banner.text_color' => [
                'sometimes',
                'string',
                'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/',
            ],
            'single_post_template.title_banner.vertical_padding' => ['sometimes', 'integer', 'min:16', 'max:160'],
            'single_post_template.title_banner.background_image' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'single_post_template.title_banner.overlay_color' => [
                'sometimes',
                'string',
                'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/',
            ],
            'single_post_template.title_banner.overlay_opacity' => ['sometimes', 'integer', 'between:0,100'],
            'primary_color' => [
                'sometimes',
                'nullable',
                'string',
                'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/',
            ],
        ]);

        if (isset($attributes['single_post_template']['sections'])) {
            $sections = $attributes['single_post_template']['sections'];
            if (! in_array('title', $sections, true) || ! in_array('content', $sections, true)) {
                throw ValidationException::withMessages([
                    'single_post_template.sections' => 'The post title and content sections must remain enabled.',
                ]);
            }
        }

        $website = $this->design->update($website, $attributes);
        $this->resolver->clearCacheForWebsite($website);

        return response()->json(['design' => $this->design->resolve($website)]);
    }

    public function update(Request $request, Website $website): JsonResponse
    {
        // System Owner does not modify individual Admin websites
        if ((int) auth()->user()->role_id === 1) {
            return response()->json(['message' => 'System Owner cannot modify individual Admin websites.'], 403);
        }

        abort_unless($website->admin_id === auth()->user()->id, 403);

        $attributes = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'url' => ['sometimes', 'required', 'url:http,https', 'max:2048'],
            'domain' => ['sometimes', 'nullable', 'string', 'max:253', 'unique:websites,domain,'.$website->id],
            'category' => ['sometimes', 'nullable', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string'],
            'language' => ['sometimes', 'nullable', 'string', 'max:10'],
            'timezone' => ['sometimes', 'nullable', 'string', 'max:80'],
            'settings' => ['sometimes', 'nullable', 'array'],
            'settings.design' => ['sometimes', 'array:theme_preset_id,header_template_id,footer_template_id,primary_color,color_overrides,header_menu,header_overrides,footer_menu,footer_overrides,single_post_template'],
            'settings.design.single_post_template' => ['sometimes', 'array:sections,title_banner'],
            'settings.design.single_post_template.sections' => ['sometimes', 'array', 'min:2', 'max:9'],
            'settings.design.single_post_template.sections.*' => [
                'required',
                'string',
                'distinct',
                Rule::in([
                    'title',
                    'metadata',
                    'excerpt',
                    'categories',
                    'content',
                    'tags',
                    'comments',
                    'comment_form',
                    'back_link',
                ]),
            ],
            'settings.design.single_post_template.title_banner' => [
                'sometimes',
                'array:background_color,text_color,vertical_padding,background_image,overlay_color,overlay_opacity',
            ],
            'settings.design.single_post_template.title_banner.background_color' => [
                'sometimes',
                'string',
                'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/',
            ],
            'settings.design.single_post_template.title_banner.text_color' => [
                'sometimes',
                'string',
                'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/',
            ],
            'settings.design.single_post_template.title_banner.vertical_padding' => [
                'sometimes',
                'integer',
                'min:16',
                'max:160',
            ],
            'settings.design.single_post_template.title_banner.background_image' => [
                'sometimes',
                'nullable',
                'string',
                'max:2048',
            ],
            'settings.design.single_post_template.title_banner.overlay_color' => [
                'sometimes',
                'string',
                'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/',
            ],
            'settings.design.single_post_template.title_banner.overlay_opacity' => [
                'sometimes',
                'integer',
                'between:0,100',
            ],
            'settings.design.theme_preset_id' => ['sometimes', 'nullable', 'integer', 'exists:theme_presets,id,is_active,1'],
            'settings.design.header_template_id' => ['sometimes', 'nullable', 'integer', 'exists:header_templates,id,is_active,1'],
            'settings.design.footer_template_id' => ['sometimes', 'nullable', 'integer', 'exists:footer_templates,id,is_active,1'],
            'settings.design.primary_color' => [
                'sometimes',
                'nullable',
                'string',
                'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/',
            ],
            'settings.design.color_overrides' => [
                'sometimes',
                'array:primaryColor,secondaryColor,accentColor,backgroundColor,surfaceColor,textColor,headingColor,linkColor,buttonColor',
            ],
            'settings.design.color_overrides.*' => [
                'nullable',
                'string',
                'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/',
            ],
            'settings.design.header_overrides' => [
                'sometimes',
                'array:backgroundColor,textColor,linkColor,buttonColor,buttonTextColor,logoUrl,showLogo,logoWidth,logoHeight,logoMargin,logoPadding',
            ],
            'settings.design.header_overrides.backgroundColor' => [
                'nullable',
                'string',
                'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/',
            ],
            'settings.design.header_overrides.textColor' => ['nullable', 'string', 'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/'],
            'settings.design.header_overrides.linkColor' => ['nullable', 'string', 'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/'],
            'settings.design.header_overrides.buttonColor' => ['nullable', 'string', 'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/'],
            'settings.design.header_overrides.buttonTextColor' => ['nullable', 'string', 'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/'],
            'settings.design.header_overrides.logoUrl' => ['nullable', 'url:http,https', 'max:2048'],
            'settings.design.header_overrides.showLogo' => ['sometimes', 'boolean'],
            'settings.design.header_overrides.logoWidth' => ['sometimes', 'integer', 'min:1', 'max:512'],
            'settings.design.header_overrides.logoHeight' => ['sometimes', 'integer', 'min:1', 'max:512'],
            'settings.design.header_overrides.logoMargin' => ['sometimes', 'array:top,right,bottom,left'],
            'settings.design.header_overrides.logoMargin.*' => ['integer', 'min:0', 'max:100'],
            'settings.design.header_overrides.logoPadding' => ['sometimes', 'array:top,right,bottom,left'],
            'settings.design.header_overrides.logoPadding.*' => ['integer', 'min:0', 'max:100'],
            'settings.design.footer_overrides' => [
                'sometimes',
                'array:backgroundColor,textColor,linkColor,logoSection,navigationSections,contactSection,socialSection,showLogo,logoUrl,logoWidth,logoHeight,logoMargin,logoPadding,description,contactEmail,contactWhatsApp,contactPhone,contactAddress,socialLinks,copyrightTemplate,showPoweredBy',
            ],
            'settings.design.footer_overrides.backgroundColor' => [
                'nullable',
                'string',
                'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/',
            ],
            'settings.design.footer_overrides.textColor' => ['nullable', 'string', 'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/'],
            'settings.design.footer_overrides.linkColor' => ['nullable', 'string', 'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/'],
            'settings.design.footer_overrides.logoSection' => ['sometimes', 'boolean'],
            'settings.design.footer_overrides.navigationSections' => ['sometimes', 'boolean'],
            'settings.design.footer_overrides.contactSection' => ['sometimes', 'boolean'],
            'settings.design.footer_overrides.socialSection' => ['sometimes', 'boolean'],
            'settings.design.footer_overrides.showLogo' => ['sometimes', 'boolean'],
            'settings.design.footer_overrides.logoUrl' => ['nullable', 'url:http,https', 'max:2048'],
            'settings.design.footer_overrides.logoWidth' => ['sometimes', 'integer', 'min:1', 'max:512'],
            'settings.design.footer_overrides.logoHeight' => ['sometimes', 'integer', 'min:1', 'max:512'],
            'settings.design.footer_overrides.logoMargin' => ['sometimes', 'array:top,right,bottom,left'],
            'settings.design.footer_overrides.logoMargin.*' => ['integer', 'min:0', 'max:100'],
            'settings.design.footer_overrides.logoPadding' => ['sometimes', 'array:top,right,bottom,left'],
            'settings.design.footer_overrides.logoPadding.*' => ['integer', 'min:0', 'max:100'],
            'settings.design.footer_overrides.description' => ['nullable', 'string', 'max:500'],
            'settings.design.footer_overrides.contactEmail' => ['nullable', 'email', 'max:254'],
            'settings.design.footer_overrides.contactWhatsApp' => ['nullable', 'string', 'max:40'],
            'settings.design.footer_overrides.contactPhone' => ['nullable', 'string', 'max:40'],
            'settings.design.footer_overrides.contactAddress' => ['nullable', 'string', 'max:300'],
            'settings.design.footer_overrides.socialLinks' => ['sometimes', 'array:facebook,instagram,linkedin,youtube,tiktok'],
            'settings.design.footer_overrides.socialLinks.*' => ['nullable', 'url:http,https', 'max:2048'],
            'settings.design.footer_overrides.copyrightTemplate' => ['nullable', 'string', 'max:240'],
            'settings.design.footer_overrides.showPoweredBy' => ['sometimes', 'boolean'],
            'settings.design.header_menu' => ['sometimes', 'array', 'max:30'],
            'settings.design.header_menu.*' => ['required', 'array:page_id,label'],
            'settings.design.header_menu.*.page_id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('website_pages', 'id')->where(
                    fn ($query) => $query
                        ->where('website_id', $website->id)
                        ->where('status', 'published'),
                ),
            ],
            'settings.design.header_menu.*.label' => ['required', 'string', 'max:80'],
            'settings.design.footer_menu' => ['sometimes', 'array', 'max:30'],
            'settings.design.footer_menu.*' => ['required', 'array:page_id,label'],
            'settings.design.footer_menu.*.page_id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('website_pages', 'id')->where(
                    fn ($query) => $query
                        ->where('website_id', $website->id)
                        ->where('status', 'published'),
                ),
            ],
            'settings.design.footer_menu.*.label' => ['required', 'string', 'max:80'],
            'status' => ['sometimes', 'nullable', 'string', 'max:20'],
        ]);

        $website->update($attributes);
        $this->resolver->clearCacheForWebsite($website->refresh());

        return response()->json(['website' => $website->refresh()], 200);
    }

    public function destroy(Request $request, Website $website): JsonResponse
    {
        // System Owner does not delete individual Admin websites
        if ((int) auth()->user()->role_id === 1) {
            return response()->json(['message' => 'System Owner cannot delete individual Admin websites.'], 403);
        }

        abort_unless($website->admin_id === auth()->user()->id, 403);

        $website->delete();

        return response()->json(['message' => 'Website deleted successfully.']);
    }

    private function authorizeWebsiteAccess(Website $website): void
    {
        $user = auth()->user();

        if (! $user) {
            abort(401);
        }

        if ((int) $user->role_id === 1) {
            return;
        }

        if ((int) $user->role_id === self::ADMIN_ROLE_ID && $website->admin_id === $user->id) {
            return;
        }

        $isMember = WebsiteTeamMember::query()
            ->where('website_id', $website->id)
            ->where('user_id', $user->id)
            ->exists();

        abort_unless($isMember, 403, 'You are not assigned to this website.');
    }
}
