@php
    $elementClasses = 'website-content-element website-content-element-'.$element['type'];
    if ($isMainSection ?? false) {
        $elementClasses .= ' is-main-section';
    }
    if ($element['customClass'] !== '') {
        $elementClasses .= ' '.$element['customClass'];
    }
    if ($isColumn ?? false) {
        $elementClasses .= ' col website-page-builder-column';
    }
    if ($element['publicStyleClass'] !== '') {
        $elementClasses .= ' '.$element['publicStyleClass'];
    }

    $customClasses = preg_split('/\s+/', $element['customClass']) ?: [];
    $isBuilderSectionContainer = in_array('website-page-builder-container', $customClasses, true);
    $elementStyle = $element['safeStyle'];
    $backgroundUrl = $element['backgroundImageUrl'];
    $backgroundStyle = $backgroundUrl
        ? ';background-image:url("'.$backgroundUrl.'");background-position:center;background-size:cover'
        : '';
    $builderStyle = $elementStyle.$backgroundStyle;
    $elementIdAttribute = $element['customId'] !== ''
        ? ' id="'.e($element['customId']).'"'
        : '';
    $layoutProperties = [
        'gap' => '0',
        'align-items' => 'stretch',
        'justify-items' => 'stretch',
        'grid-auto-flow' => 'row',
    ];
    if (($isMainSection ?? false) && in_array('website-page-hero', $customClasses, true)) {
        $layoutProperties['gap'] = '16px';
    }
    foreach (array_keys($layoutProperties) as $property) {
        if (preg_match('/(?:^|;)'.preg_quote($property, '/').':([^;]+)/', $elementStyle, $matches) === 1) {
            $layoutProperties[$property] = $matches[1];
        }
    }
    if ($isBuilderSectionContainer) {
        $layoutProperties['gap'] = '16px';
    }
    $paragraphs = array_filter(array_map(
        'trim',
        preg_split('/\n\s*\n/', trim($element['body'])) ?: [],
    ));
@endphp

@if ($element['type'] === 'legacySection' && is_array($element['legacySection']))
    @include('websites.partials.section', ['section' => $element['legacySection']])
@elseif ($element['type'] === 'container')
    <div
        class="{{ $elementClasses }}{{ $element['direction'] === 'row' ? ' is-horizontal-container' : '' }}"
        {!! $elementIdAttribute !!}
        style="{{ $builderStyle }};grid-template-columns:minmax(0, 1fr)"
        @if ($element['interaction'] === 'revealOnScroll') data-section-interaction="reveal-on-scroll" @endif
    >
        <div
            class="website-content-container-children"
            style="box-sizing:border-box;display:{{ $isBuilderSectionContainer ? 'flex' : 'grid' }};{{ $isBuilderSectionContainer ? 'flex-direction:column;' : '' }}width:100%;{{ ($isMainSection ?? false) && ! in_array('website-page-builder-section', $customClasses, true) && ! in_array('website-page-container-fluid', $customClasses, true) ? 'max-width:1120px;margin-inline:auto;' : '' }}gap:{{ $layoutProperties['gap'] }};align-items:{{ $layoutProperties['align-items'] }};justify-items:{{ $layoutProperties['justify-items'] }};grid-auto-flow:{{ $layoutProperties['grid-auto-flow'] }};grid-template-columns:{{ $element['gridTemplateColumns'] }}"
        >
            @foreach ($element['children'] as $child)
                @include('websites.partials.builder-element', [
                    'element' => $child,
                    'isMainSection' => false,
                    'isColumn' => $element['direction'] === 'row'
                        && in_array('website-page-builder-row', $customClasses, true),
                ])
            @endforeach
        </div>
    </div>
@elseif ($element['type'] === 'htmlElement')
    @php
        $tagAttributes = ' class="'.e($elementClasses).'"'.$elementIdAttribute;
        if ($builderStyle !== '') {
            $tagAttributes .= ' style="'.e($builderStyle).'"';
        }
    @endphp
    {!! '<'.$element['tag'].$tagAttributes.'>' !!}
        {{ $element['body'] }}
        @foreach ($element['children'] as $child)
            @include('websites.partials.builder-element', ['element' => $child, 'isMainSection' => false])
        @endforeach
    {!! '</'.$element['tag'].'>' !!}
@elseif ($element['type'] === 'heading')
    @if ($element['heading'] !== '')
        <h2 class="{{ $elementClasses }}" {!! $elementIdAttribute !!} style="{{ $builderStyle }}">{{ $element['heading'] }}</h2>
    @endif
@elseif ($element['type'] === 'text')
    @php($textBackgroundStyle = $backgroundUrl
        ? ';background-image:linear-gradient(rgba(255,255,255,.82),rgba(255,255,255,.82)),url("'.$backgroundUrl.'");background-position:center;background-size:cover'
        : '')
    <div class="{{ $elementClasses }}{{ $backgroundUrl ? ' website-content-element-feature-item' : '' }}" {!! $elementIdAttribute !!} style="{{ $elementStyle.$textBackgroundStyle }}">
        @foreach ($paragraphs as $paragraph)
            <p>{{ $paragraph }}</p>
        @endforeach
    </div>
@elseif ($element['type'] === 'image')
    <div class="{{ $elementClasses }}" {!! $elementIdAttribute !!} style="{{ $builderStyle }}">
        @if ($element['imageUrl'])
            <img class="website-content-image" src="{{ $element['imageUrl'] }}" alt="{{ $element['imageAlt'] }}">
        @endif
    </div>
@elseif ($element['type'] === 'button')
    @if ($element['buttonText'] !== '')
        @if ($element['buttonUrl'])
            <a class="{{ $elementClasses }} website-content-section-button" href="{{ $publicPath($element['buttonUrl']) }}" {!! $elementIdAttribute !!} style="{{ $builderStyle }}">{{ $element['buttonText'] }}</a>
        @else
            <span class="{{ $elementClasses }} website-content-section-button" {!! $elementIdAttribute !!} style="{{ $builderStyle }}">{{ $element['buttonText'] }}</span>
        @endif
    @endif
@elseif ($element['type'] === 'anchor')
    @if ($element['buttonUrl'])
        <a class="{{ $elementClasses }}" href="{{ $publicPath($element['buttonUrl']) }}" {!! $elementIdAttribute !!} style="{{ $builderStyle }}">{{ $element['buttonText'] ?: $element['body'] }}</a>
    @else
        <span class="{{ $elementClasses }}" {!! $elementIdAttribute !!} style="{{ $builderStyle }}">{{ $element['buttonText'] ?: $element['body'] }}</span>
    @endif
@elseif ($element['type'] === 'features')
    <div class="{{ $elementClasses }}" {!! $elementIdAttribute !!} style="{{ $builderStyle }}">
        @if ($element['heading'] !== '')
            <h3>{{ $element['heading'] }}</h3>
        @endif
        @foreach ($paragraphs as $paragraph)
            <p>{{ $paragraph }}</p>
        @endforeach
        @if ($element['items'] !== [])
            <ul>
                @foreach ($element['items'] as $index => $item)
                    @php($itemBackground = $element['itemBackgroundImageUrls'][$index] ?? null)
                    <li @if ($itemBackground) style="background-image:linear-gradient(rgba(255,255,255,.82),rgba(255,255,255,.82)),url(&quot;{{ $itemBackground }}&quot;);background-position:center;background-size:cover" @endif>
                        {{ $item }}
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
@elseif ($element['type'] === 'accordion')
    <div class="{{ $elementClasses }}" {!! $elementIdAttribute !!} style="{{ $builderStyle }}">
        @foreach ($element['accordionItems'] as $item)
            <details class="website-content-accordion-item">
                <summary>{{ $item['title'] }}</summary>
                <div class="website-content-accordion-panel">
                    @foreach (array_filter(array_map('trim', preg_split('/\n\s*\n/', trim($item['content'])) ?: [])) as $paragraph)
                        <p>{{ $paragraph }}</p>
                    @endforeach
                </div>
            </details>
        @endforeach
    </div>
@elseif ($element['type'] === 'carousel')
    <div class="{{ $elementClasses }} website-content-carousel" {!! $elementIdAttribute !!} style="{{ $builderStyle }}">
        @foreach ($element['carouselSlides'] as $slide)
            <figure class="website-content-carousel-slide">
                @if ($slide['imageUrl'])
                    <img class="website-content-image" src="{{ $slide['imageUrl'] }}" alt="{{ $slide['heading'] }}">
                @endif
                @if ($slide['heading'] !== '')
                    <h3>{{ $slide['heading'] }}</h3>
                @endif
                @if ($slide['caption'] !== '')
                    <figcaption>{{ $slide['caption'] }}</figcaption>
                @endif
            </figure>
        @endforeach
    </div>
@elseif ($element['type'] === 'testimonialCarousel')
    <section class="{{ $elementClasses }} website-content-testimonial-carousel" aria-label="Customer testimonials" {!! $elementIdAttribute !!} style="{{ $builderStyle }}">
        @if ($element['heading'] !== '')
            <h2>{{ $element['heading'] }}</h2>
        @endif
        @foreach ($element['testimonials'] as $testimonial)
            <blockquote class="website-content-testimonial-slide">
                <p>{{ $testimonial['quote'] }}</p>
                <footer>{{ $testimonial['name'] }}@if ($testimonial['role'] !== '') - {{ $testimonial['role'] }}@endif</footer>
            </blockquote>
        @endforeach
    </section>
@elseif ($element['type'] === 'video')
    @if ($element['videoUrl'])
        <video class="{{ $elementClasses }}" src="{{ $element['videoUrl'] }}" controls preload="metadata" {!! $elementIdAttribute !!} style="{{ $builderStyle }}">
            Your browser does not support embedded video.
        </video>
    @endif
@elseif ($element['type'] === 'divider')
    <hr class="{{ $elementClasses }}" {!! $elementIdAttribute !!} style="{{ $builderStyle }}">
@elseif ($element['type'] === 'spacer')
    <div class="{{ $elementClasses }} website-content-element-spacer" aria-hidden="true" {!! $elementIdAttribute !!} style="{{ $builderStyle }}"></div>
@elseif ($element['type'] === 'icon')
    <span class="{{ $elementClasses }}" aria-label="{{ $element['imageAlt'] ?: 'Icon' }}" {!! $elementIdAttribute !!} style="{{ $builderStyle }}">{{ $element['body'] ?: '*' }}</span>
@endif
