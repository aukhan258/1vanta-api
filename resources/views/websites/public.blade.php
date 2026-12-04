<!doctype html>
<html lang="{{ $website->language ?: 'en' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $page?->seo_title ?: ($page?->title ?: $website->name) }}</title>
    @if ($page?->meta_description ?: $website->description)
        <meta name="description" content="{{ $page?->meta_description ?: $website->description }}">
    @endif
    @if ($faviconUrl)
        <link rel="icon" href="{{ $faviconUrl }}">
    @endif
    <link rel="stylesheet" href="{{ asset('css/website-public.css') }}">
</head>
<body>
<main class="public-website-entry" style="{{ $publicStyle }}">
    <header
        class="public-website-header public-header-{{ $headerLayout }} public-logo-{{ $logoPlacement }} public-name-{{ $websiteNamePlacement }}"
        dir="{{ in_array($header['direction'] ?? null, ['ltr', 'rtl'], true) ? $header['direction'] : 'ltr' }}"
    >
        <a class="public-website-brand" href="/">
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
                <a href="{{ $item['path'] }}">{{ $item['label'] }}</a>
            @endforeach
        </nav>
        <details class="public-mobile-nav">
            <summary aria-label="Open navigation">Menu</summary>
            <nav aria-label="Website pages">
                @foreach ($headerMenu as $item)
                    <a href="{{ $item['path'] }}">{{ $item['label'] }}</a>
                @endforeach
            </nav>
        </details>
        @if (($header['layout'] ?? null) === 'logo-navigation-action')
            <a class="public-website-action" href="{{ $actionHref }}">Get started</a>
        @endif
    </header>

    <article class="public-website-card">
        <h1>{{ $page?->title ?? $website->name }}</h1>
        @if ($page)
            <div class="website-page-sections">
                @foreach ($elements as $element)
                    @include('websites.partials.element', ['element' => $element])
                @endforeach
            </div>
        @else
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
                        <a class="public-website-footer-brand" href="/">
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
                        <a href="{{ $item['path'] }}">{{ $item['label'] }}</a>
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
                        <a href="{{ $contactPage['path'] }}">Get in touch</a>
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
</script>
</body>
</html>
