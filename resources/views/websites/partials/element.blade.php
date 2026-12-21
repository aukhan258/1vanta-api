@if (($element['builderVersion'] ?? null) === 3)
    @include('websites.partials.builder-element', ['element' => $element, 'isMainSection' => $isMainSection ?? false])
@else
@php
    $elementStyle = $element['safeStyle'] ?? '';
    $backgroundUrl = $element['backgroundImageUrl'] ?? null;
    $itemParagraphs = preg_split('/\n\s*\n/', trim($element['body'] ?? '')) ?: [];
    $containerBackgroundStyle = $backgroundUrl
        ? ';background-image:url("'.$backgroundUrl.'");background-position:center;background-size:cover'
        : '';
    $textBackgroundStyle = $backgroundUrl
        ? ';background-image:linear-gradient(rgba(255,255,255,.82),rgba(255,255,255,.82)),url("'.$backgroundUrl.'");background-position:center;background-size:cover'
        : '';
@endphp

@if (($element['type'] ?? null) === 'legacySection' && is_array($element['legacySection'] ?? null))
    @include('websites.partials.section', ['section' => $element['legacySection']])
@elseif (($element['type'] ?? null) === 'container')
    <div
        class="website-content-element website-content-element-container"
        style="grid-template-columns: {{ ($element['direction'] ?? 'column') === 'row' ? 'repeat('.$element['columns'].', minmax(0, 1fr))' : 'minmax(0, 1fr)' }};{{ $elementStyle }}{{ $containerBackgroundStyle }}"
        @if (($element['interaction'] ?? null) === 'revealOnScroll') data-section-interaction="reveal-on-scroll" @endif
    >
        @foreach ($element['children'] as $child)
            @include('websites.partials.element', ['element' => $child])
        @endforeach
    </div>
@elseif (($element['type'] ?? null) === 'heading')
    @if (($element['heading'] ?? '') !== '')
        <h2 class="website-content-element website-content-element-heading" style="{{ $elementStyle }}">{{ $element['heading'] }}</h2>
    @endif
@elseif (($element['type'] ?? null) === 'text')
    <div
        class="website-content-element website-content-element-text{{ $backgroundUrl ? ' website-content-element-feature-item' : '' }}"
        style="{{ $elementStyle }}{{ $textBackgroundStyle }}"
    >
        @foreach (array_filter(array_map('trim', $itemParagraphs)) as $paragraph)
            <p>{{ $paragraph }}</p>
        @endforeach
    </div>
@elseif (($element['type'] ?? null) === 'image')
    <div class="website-content-element website-content-element-image" style="{{ $elementStyle }}">
        @if (! empty($element['imageUrl']))
            <img class="website-content-image" src="{{ $element['imageUrl'] }}" alt="{{ $element['imageAlt'] }}">
        @else
            <div class="website-content-image-placeholder"></div>
        @endif
    </div>
@elseif (($element['type'] ?? null) === 'button')
    @if (($element['buttonText'] ?? '') !== '')
        @if (! empty($element['buttonUrl']))
            <a class="website-content-element website-content-section-button" href="{{ $publicPath($element['buttonUrl']) }}" style="{{ $elementStyle }}">{{ $element['buttonText'] }}</a>
        @else
            <span class="website-content-element website-content-section-button" style="{{ $elementStyle }}">{{ $element['buttonText'] }}</span>
        @endif
    @endif
@elseif (($element['type'] ?? null) === 'features')
    <div class="website-content-element website-content-element-features" style="{{ $elementStyle }}">
        @if (($element['heading'] ?? '') !== '')
            <h3>{{ $element['heading'] }}</h3>
        @endif
        @foreach (array_filter(array_map('trim', $itemParagraphs)) as $paragraph)
            <p>{{ $paragraph }}</p>
        @endforeach
        @if (! empty($element['items']))
            <ul>
                @foreach ($element['items'] as $index => $item)
                    <li @if (! empty($element['itemBackgroundImageUrls'][$index])) style="background-image:linear-gradient(rgba(255,255,255,.82),rgba(255,255,255,.82)),url(&quot;{{ $element['itemBackgroundImageUrls'][$index] }}&quot;);background-position:center;background-size:cover" @endif>
                        {{ $item }}
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
@endif
@endif
