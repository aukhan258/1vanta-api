<!doctype html>
<html lang="{{ $website->language ?: 'en' }}">
<head>
    @php($blogPost = is_array($blog['post'] ?? null) ? $blog['post'] : null)
    @php($documentTitle = ($blogPost['seo_title'] ?? null) ?: ($blogPost['title'] ?? null) ?: ($blog && $blog['mode'] === 'listing' ? 'Blog | '.$website->name : ($page?->seo_title ?: $page?->title ?: $website->name)))
    @php($documentDescription = ($blogPost['meta_description'] ?? null) ?: ($blogPost['excerpt'] ?? null) ?: ($page?->meta_description ?: $website->description))
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $documentTitle }}</title>
    @if ($documentDescription)
        <meta name="description" content="{{ $documentDescription }}">
    @endif
    @if ($faviconUrl)
        <link rel="icon" href="{{ $faviconUrl }}">
    @endif
    <link rel="stylesheet" href="{{ asset('css/website-public.css') }}">
    @if ($responsiveStyles !== '')
        <style>{!! $responsiveStyles !!}</style>
    @endif
</head>
<body>
<main class="public-website-entry" style="{{ $publicStyle }}">
    <header
        class="public-website-header public-header-{{ $headerLayout }} public-logo-{{ $logoPlacement }} public-name-{{ $websiteNamePlacement }}"
        dir="{{ in_array($header['direction'] ?? null, ['ltr', 'rtl'], true) ? $header['direction'] : 'ltr' }}"
    >
        <a class="public-website-brand" href="{{ $publicPath('/') }}">
            @if (($header['showLogo'] ?? true) !== false)
                @if ($logoUrl)
                    <img class="public-website-logo-image" src="{{ $logoUrl }}" alt="" width="{{ $logoWidth }}" height="{{ $logoHeight }}">
                @else
                    <span class="public-website-logo-mark" aria-hidden="true">1</span>
                @endif
            @endif
            @if (($header['websiteNamePlacement'] ?? null) !== 'hidden')
                <span>{{ $website->name }}</span>
            @endif
        </a>
        <nav class="public-website-navigation" aria-label="Website pages">
            @foreach ($headerMenu as $item)
                <a href="{{ $publicPath($item['path']) }}">{{ $item['label'] }}</a>
            @endforeach
        </nav>
        <details class="public-mobile-nav">
            <summary aria-label="Open navigation">Menu</summary>
            <nav aria-label="Website pages">
                @foreach ($headerMenu as $item)
                    <a href="{{ $publicPath($item['path']) }}">{{ $item['label'] }}</a>
                @endforeach
            </nav>
        </details>
        @if (($header['layout'] ?? null) === 'logo-navigation-action')
            <a class="public-website-action" href="{{ $publicPath($actionHref) }}">Get started</a>
        @endif
    </header>

    @php($isBuilderPage = $page && (($elements[0]['builderVersion'] ?? null) === 3))
    @php($isBlogPost = $blog && (($blog['mode'] ?? null) === 'post'))
    <article class="public-website-card{{ $isBuilderPage ? ' public-website-card-builder' : '' }}{{ $isBlogPost ? ' public-website-card-post' : '' }}">
        @if ($blog)
            @if ($blog['mode'] === 'listing')
                <h1>Blog</h1>
                @if ($website->description)
                    <p>{{ $website->description }}</p>
                @endif
            @endif
            @include('websites.partials.blog', ['blog' => $blog, 'publicRenderer' => $publicRenderer])
        @elseif ($page)
            @if ($showPageTitle)
                <h1>{{ $page->title }}</h1>
            @endif
            <div class="website-page-sections{{ $isBuilderPage ? ' website-page-builder-content' : '' }}">
                @foreach ($elements as $element)
                    @include('websites.partials.element', ['element' => $element, 'isMainSection' => $isBuilderPage])
                @endforeach
            </div>
            @if ($customCode['html'] !== '' || $customCode['css'] !== '' || $customCode['javascript'] !== '')
                @include('websites.partials.custom-code', ['customCode' => $customCode])
            @endif
        @else
            <h1>{{ $website->name }}</h1>
            <p class="public-website-message">This page is not available or has not been published.</p>
        @endif
    </article>

    <footer
        class="public-website-footer"
        dir="{{ in_array($footer['direction'] ?? null, ['ltr', 'rtl'], true) ? $footer['direction'] : 'ltr' }}"
    >
        <div class="public-website-footer-columns public-footer-columns-{{ $footerColumns }}">
            @if (($footer['logoSection'] ?? true) !== false)
                <section>
                    @if (($footer['showLogo'] ?? true) !== false)
                        <a class="public-website-footer-brand" href="{{ $publicPath('/') }}">
                            @if ($footerLogoUrl)
                                <img
                                    class="public-website-footer-logo-image"
                                    src="{{ $footerLogoUrl }}"
                                    alt="{{ $website->name }}"
                                    width="{{ $footerLogoWidth }}"
                                    height="{{ $footerLogoHeight }}"
                                >
                            @else
                                <strong>{{ $website->name }}</strong>
                            @endif
                        </a>
                    @endif
                    <span>{{ is_string($footer['description'] ?? null) ? $footer['description'] : ($website->description ?: 'Welcome to our website.') }}</span>
                </section>
            @endif
            @if (($footer['navigationSections'] ?? true) !== false)
                <section>
                    <strong>Explore</strong>
                    @foreach ($footerMenu as $item)
                        <a href="{{ $publicPath($item['path']) }}">{{ $item['label'] }}</a>
                    @endforeach
                </section>
            @endif
            @if (($footer['contactSection'] ?? true) !== false)
                <section>
                    <strong>Contact</strong>
                    @if (is_string($footer['contactEmail'] ?? null) && $footer['contactEmail'] !== '')
                        <a href="mailto:{{ $footer['contactEmail'] }}">{{ $footer['contactEmail'] }}</a>
                    @endif
                    @if (is_string($footer['contactPhone'] ?? null) && $footer['contactPhone'] !== '')
                        <a href="tel:{{ $footer['contactPhone'] }}">{{ $footer['contactPhone'] }}</a>
                    @endif
                    @if (is_string($footer['contactAddress'] ?? null) && $footer['contactAddress'] !== '')
                        <span class="public-website-footer-address">{{ $footer['contactAddress'] }}</span>
                    @endif
                    @if (empty($footer['contactEmail']) && empty($footer['contactPhone']) && empty($footer['contactAddress']) && $contactPage)
                        <a href="{{ $publicPath($contactPage['path']) }}">Get in touch</a>
                    @endif
                </section>
            @endif
            @if (($footer['socialSection'] ?? false) === true)
                <section>
                    <strong>Connect</strong>
                    @forelse ($socialLinks as $link)
                        <a href="{{ $link['url'] }}" rel="noopener noreferrer" target="_blank">{{ $link['label'] }}</a>
                    @empty
                        <span>Follow us</span>
                    @endforelse
                </section>
            @endif
        </div>
        <div class="public-website-copyright">{{ $copyright }}</div>
    </footer>
</main>
<script>
    window.addEventListener('message', (event) => {
        const data = event.data;
        if (
            !data ||
            typeof data !== 'object' ||
            data.type !== 'website-page-custom-code-size' ||
            typeof data.height !== 'number' ||
            !Number.isFinite(data.height)
        ) {
            return;
        }

        document.querySelectorAll('iframe.website-public-custom-code').forEach((frame) => {
            if (frame.contentWindow === event.source) {
                frame.style.height = `${Math.max(180, Math.min(5000, Math.ceil(data.height)))}px`;
            }
        });
    });

    document.querySelectorAll('.website-content-element-container[data-section-interaction="reveal-on-scroll"], .website-content-section[data-section-interaction="reveal-on-scroll"]').forEach((element) => {
        if (!('IntersectionObserver' in window)) return;
        element.classList.add('is-reveal-pending');
        const observer = new IntersectionObserver((entries) => {
            if (entries.some((entry) => entry.isIntersecting)) {
                element.classList.remove('is-reveal-pending');
                element.classList.add('is-reveal-visible');
                observer.disconnect();
            }
        }, { threshold: 0.1 });
        observer.observe(element);
    });

    document.querySelectorAll('[data-blog-comment-form]').forEach((form) => {
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const submit = form.querySelector('button[type="submit"]');
            const error = form.querySelector('[data-comment-error]');
            const success = form.querySelector('[data-comment-success]');
            error.hidden = true;
            success.hidden = true;
            submit.disabled = true;

            try {
                const values = new FormData(form);
                const response = await fetch(form.dataset.endpoint, {
                    method: 'POST',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        host: form.dataset.host,
                        website_id: form.dataset.websiteId,
                        author_name: values.get('author_name'),
                        author_email: values.get('author_email'),
                        body: values.get('body'),
                    }),
                });
                const result = await response.json();
                if (!response.ok) {
                    const validationError = result.errors ? Object.values(result.errors).flat()[0] : null;
                    throw new Error(validationError || result.message || 'Your comment could not be submitted.');
                }

                form.reset();
                success.textContent = 'Thanks. Your comment was submitted and is awaiting approval.';
                success.hidden = false;
            } catch (exception) {
                error.textContent = exception instanceof Error
                    ? exception.message
                    : 'Your comment could not be submitted. Please try again.';
                error.hidden = false;
            } finally {
                submit.disabled = false;
            }
        });
    });
</script>
</body>
</html>
