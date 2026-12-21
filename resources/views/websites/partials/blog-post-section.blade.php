@switch($section)
@case('title')
<header class="public-blog-title-banner{{ $titleBannerImage ? ' has-background-image' : '' }}"
    style="--public-blog-title-background: {{ $titleBanner['background_color'] }}; --public-blog-title-color: {{ $titleBanner['text_color'] }}; --public-blog-title-padding: {{ (int) $titleBanner['vertical_padding'] }}px; --public-blog-title-overlay-color: {{ $titleBanner['overlay_color'] ?? '#000000' }}; --public-blog-title-overlay-opacity: {{ ((int) ($titleBanner['overlay_opacity'] ?? 45)) / 100 }}">
    @if ($titleBannerImage)
    <img class="public-blog-title-image" src="{{ $titleBannerImage }}" alt="" aria-hidden="true">
    @endif
    <h1>{{ $post['title'] }}</h1>
</header>
@break
@case('metadata')
@if (! empty($post['published_at']) || ! empty($post['author_name']))
<section class="public-blog-sidebar-section">
    <h2>Post details</h2>
    <div class="public-blog-meta">
        @if (! empty($post['author_name']))
        <span>By {{ $post['author_name'] }}</span>
        @endif
        @if (! empty($post['published_at']))
        <time
            datetime="{{ $post['published_at'] }}">{{ \Illuminate\Support\Carbon::parse($post['published_at'])->format('F j, Y') }}</time>
        @endif
    </div>
</section>
@endif
@break
@case('excerpt')
@if (! empty($post['excerpt']))
<p class="public-blog-excerpt">{{ $post['excerpt'] }}</p>
@endif
@break
@case('categories')
@if (count($post['categories'] ?? []) > 0)
<section class="public-blog-sidebar-section">
    <h2>Categories</h2>
    <ul class="public-blog-terms" aria-label="Categories">
        @foreach ($post['categories'] as $category)
        <li>{{ $category }}</li>
        @endforeach
    </ul>
</section>
@endif
@break
@case('content')
<div class="public-blog-content">
    @foreach ($post['content'] as $block)
    @if (($block['type'] ?? null) === 'paragraph')
    {!! $block['text'] ?? '' !!}
    @elseif (($block['type'] ?? null) === 'heading')
    @switch((int) ($block['level'] ?? 2))
    @case(1)<h1>{{ $block['text'] ?? '' }}</h1>@break
    @case(2)<h2>{{ $block['text'] ?? '' }}</h2>@break
    @case(3)<h3>{{ $block['text'] ?? '' }}</h3>@break
    @case(4)<h4>{{ $block['text'] ?? '' }}</h4>@break
    @case(5)<h5>{{ $block['text'] ?? '' }}</h5>@break
    @case(6)<h6>{{ $block['text'] ?? '' }}</h6>@break
    @default<h2>{{ $block['text'] ?? '' }}</h2>
    @endswitch
    @elseif (($block['type'] ?? null) === 'quote')
    <blockquote>{!! $block['text'] ?? '' !!}</blockquote>
    @elseif (($block['type'] ?? null) === 'separator')
    <hr>
    @elseif (($block['type'] ?? null) === 'list')
    @if (($block['ordered'] ?? false) === true)
    <ol>
        @foreach (($block['items'] ?? []) as $item)
        <li>{{ $item }}</li>
        @endforeach
    </ol>
    @else
    <ul>
        @foreach (($block['items'] ?? []) as $item)
        <li>{{ $item }}</li>
        @endforeach
    </ul>
    @endif
    @elseif (($block['type'] ?? null) === 'image')
    @php($imageUrl = $publicRenderer->safeImageUrl((string) ($block['src'] ?? '')))
    @if ($imageUrl)
    <figure>
        <img src="{{ $imageUrl }}" alt="{{ $block['alt'] ?? '' }}">
        @if (! empty($block['caption']))
        <figcaption>{{ $block['caption'] }}</figcaption>
        @endif
    </figure>
    @endif
    @elseif (($block['type'] ?? null) === 'button')
    @php($buttonUrl = $publicRenderer->safeUrl((string) ($block['url'] ?? '')))
    @if ($buttonUrl)
    <a class="public-blog-button" href="{{ $buttonUrl }}">{{ $block['label'] ?? 'Learn more' }}</a>
    @endif
    @endif
    @endforeach
</div>
@break
@case('tags')
@if (count($post['tags'] ?? []) > 0)
<section class="public-blog-sidebar-section">
    <h2>Tags</h2>
    <ul class="public-blog-terms public-blog-tags" aria-label="Tags">
        @foreach ($post['tags'] as $tag)
        <li>#{{ $tag }}</li>
        @endforeach
    </ul>
</section>
@endif
@break
@case('comments')
@if (count($post['comments'] ?? []) > 0)
<section class="public-blog-comments" aria-labelledby="public-blog-comments-heading">
    <h2 id="public-blog-comments-heading">Comments</h2>
    @foreach ($post['comments'] as $comment)
    <article class="public-blog-comment">
        <h3>{{ $comment['author_name'] }}</h3>
        <time
            datetime="{{ $comment['created_at'] }}">{{ \Illuminate\Support\Carbon::parse($comment['created_at'])->format('F j, Y') }}</time>
        <p>{{ $comment['body'] }}</p>
    </article>
    @endforeach
</section>
@endif
@break
@case('comment_form')
@if ($post['allow_comments'])
<section class="public-blog-comment-form-section" aria-labelledby="public-blog-comment-form-heading">
    <h2 id="public-blog-comment-form-heading">Leave a comment</h2>
    <form class="public-blog-comment-form" data-blog-comment-form
        data-endpoint="{{ url('/api/public-websites/blog/'.rawurlencode($post['slug']).'/comments') }}"
        data-host="{{ request()->getHost() }}"
        data-website-id="{{ $website->id }}">
        <label>
            Name
            <input name="author_name" type="text" autocomplete="name" maxlength="120" required>
        </label>
        <label>
            Email (not displayed publicly)
            <input name="author_email" type="email" autocomplete="email" maxlength="254" required>
        </label>
        <label>
            Comment
            <textarea name="body" rows="5" maxlength="5000" required></textarea>
        </label>
        <button type="submit">Submit for approval</button>
        <p class="public-blog-form-error" data-comment-error role="alert" hidden></p>
        <p class="public-blog-form-success" data-comment-success role="status" hidden></p>
    </form>
</section>
@endif
@break
@case('back_link')
<p><a class="public-blog-back-link" href="{{ $publicPath('/blog') }}">Back to all articles</a></p>
@break
@endswitch