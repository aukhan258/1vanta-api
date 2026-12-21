@if ($blog['mode'] === 'listing')
<div class="public-blog-list">
    @forelse ($blog['posts'] as $post)
    <article class="public-blog-card">
        @php($featuredImage = $publicRenderer->safeImageUrl((string) ($post['featured_image'] ?? '')))
        @if ($featuredImage)
        <a class="public-blog-featured-image" href="{{ $publicPath('/blog/'.$post['slug']) }}">
            <img src="{{ $featuredImage }}" alt="{{ $post['title'] }}">
        </a>
        @endif
        <div class="public-blog-card-content">
            @if (! empty($post['published_at']))
            <time
                datetime="{{ $post['published_at'] }}">{{ \Illuminate\Support\Carbon::parse($post['published_at'])->format('F j, Y') }}</time>
            @endif
            <h2><a href="{{ $publicPath('/blog/'.$post['slug']) }}">{{ $post['title'] }}</a></h2>
            @if (! empty($post['excerpt']))
            <p>{{ $post['excerpt'] }}</p>
            @endif
            <!-- @if (count($post['categories'] ?? []) > 0)
            <div class="public-blog-terms" aria-label="Categories">
                @foreach ($post['categories'] as $category)
                <span>{{ $category }}</span>
                @endforeach
            </div>
            @endif -->
            <a class="public-blog-read-more" href="{{ $publicPath('/blog/'.$post['slug']) }}">Read article</a>
        </div>
    </article>
    @empty
    <p class="public-website-message">No articles have been published yet.</p>
    @endforelse
</div>

@if ($blog['pagination']['last_page'] > 1)
<nav class="public-blog-pagination" aria-label="Blog pages">
    @if ($blog['pagination']['current_page'] > 1)
    <a href="{{ request()->fullUrlWithQuery(['page' => $blog['pagination']['current_page'] - 1]) }}">Newer posts</a>
    @endif
    <span>Page {{ $blog['pagination']['current_page'] }} of {{ $blog['pagination']['last_page'] }}</span>
    @if ($blog['pagination']['has_more'])
    <a href="{{ request()->fullUrlWithQuery(['page' => $blog['pagination']['current_page'] + 1]) }}">Older posts</a>
    @endif
</nav>
@endif
@else
@php($post = $blog['post'])
@php($singlePostSections = $design['single_post_template']['sections'] ?? ['title', 'metadata', 'excerpt', 'categories',
'content', 'tags', 'comments', 'comment_form', 'back_link'])
@php($titleBanner = $design['single_post_template']['title_banner'] ?? ['background_color' => '#17212b', 'text_color' =>
'#ffffff', 'vertical_padding' => 64, 'overlay_color' => '#000000', 'overlay_opacity' => 45])
@php($postLayout = $post['layout'] ?? ['content_width' => 'container', 'sidebar_enabled' => true, 'sidebar_sections' =>
['metadata', 'categories', 'tags'], 'sidebar_width' => 280])
@php($titleBanner['background_color'] = $postLayout['hero_background_color'] ?? $titleBanner['background_color'])
@php($titleBanner['text_color'] = $postLayout['hero_text_color'] ?? $titleBanner['text_color'])
@php($titleBanner['overlay_color'] = $postLayout['hero_overlay_color'] ?? $titleBanner['overlay_color'])
@php($titleBanner['overlay_opacity'] = $postLayout['hero_overlay_opacity'] ?? $titleBanner['overlay_opacity'])
@php($titleBanner['vertical_padding'] = $postLayout['hero_vertical_padding'] ?? $titleBanner['vertical_padding'])
@php($titleBannerImage = $publicRenderer->safeImageUrl((string) ($postLayout['hero_background_image'] ?? '')) ?:
$publicRenderer->safeImageUrl((string) ($post['featured_image'] ?? '')) ?: $publicRenderer->safeImageUrl((string)
($titleBanner['background_image'] ?? '')))
@php($sidebarSections = $postLayout['sidebar_sections'] ?? ['metadata', 'categories', 'tags'])
@php($detailSections = ['metadata', 'categories', 'tags'])
@php($showSidebar = ($postLayout['sidebar_enabled'] ?? true) && ((in_array('metadata', $singlePostSections, true) &&
in_array('metadata', $sidebarSections, true) && (! empty($post['published_at']) || ! empty($post['author_name']))) ||
(in_array('categories', $singlePostSections, true) && in_array('categories', $sidebarSections, true) &&
count($post['categories'] ?? []) > 0) || (in_array('tags', $singlePostSections, true) && in_array('tags',
$sidebarSections, true) && count($post['tags'] ?? []) > 0)))
<article class="public-blog-article">
    @foreach ($singlePostSections as $section)
    @if ($section === 'title')
    @include('websites.partials.blog-post-section')
    @endif
    @endforeach
    <div class="public-blog-post-layout{{ $postLayout['content_width'] === 'fluid' ? ' is-fluid' : '' }}{{ $showSidebar ? ' has-sidebar' : '' }}"
        style="--public-blog-sidebar-max-width: {{ (int) ($postLayout['sidebar_width'] ?? 280) }}px">
        <div class="public-blog-post-main">
            @foreach ($singlePostSections as $section)
            @if ($section !== 'title' && ! in_array($section, $detailSections, true))
            @include('websites.partials.blog-post-section')
            @endif
            @endforeach
        </div>
        @if ($showSidebar)
        <aside class="public-blog-post-sidebar" aria-label="Post details">
            @foreach ($singlePostSections as $section)
            @if (in_array($section, $detailSections, true) && in_array($section, $sidebarSections, true))
            @include('websites.partials.blog-post-section')
            @endif
            @endforeach
        </aside>
        @endif
    </div>
</article>
@endif