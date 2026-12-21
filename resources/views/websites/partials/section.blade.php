@php
    $heading = $section['heading'] ?? '';
    $bodyParagraphs = preg_split('/\n\s*\n/', trim($section['body'] ?? '')) ?: [];
    $backgroundUrl = $section['backgroundImageUrl'] ?? null;
    $interaction = ($section['interaction'] ?? 'none') === 'revealOnScroll';
    $sectionStyle = $section['safeStyle'] ?? '';
    if ($backgroundUrl) {
        $sectionStyle .= ';background-image:url(&quot;'.$backgroundUrl.'&quot;);background-position:center;background-size:cover';
    }
@endphp

<section
    class="website-content-section website-content-section-{{ $section['type'] }}"
    style="{{ $sectionStyle }}"
    @if ($interaction) data-section-interaction="reveal-on-scroll" @endif
>
    @if ($section['type'] === 'hero')
        <div class="website-content-section-inner">
            <span class="website-content-section-kicker">INTRODUCTION</span>
            <h2>{{ $heading }}</h2>
            @foreach (array_filter(array_map('trim', $bodyParagraphs)) as $paragraph)
                <p>{{ $paragraph }}</p>
            @endforeach
            @if ($section['buttonText'] !== '')
                @if ($section['buttonUrl'])
                    <a class="website-content-section-button" href="{{ $publicPath($section['buttonUrl']) }}">{{ $section['buttonText'] }}</a>
                @else
                    <span class="website-content-section-button">{{ $section['buttonText'] }}</span>
                @endif
            @endif
        </div>
    @elseif ($section['type'] === 'text')
        @if ($heading !== '')
            <h2>{{ $heading }}</h2>
        @endif
        @foreach (array_filter(array_map('trim', $bodyParagraphs)) as $paragraph)
            <p>{{ $paragraph }}</p>
        @endforeach
    @elseif ($section['type'] === 'image')
        @if ($heading !== '')
            <h2>{{ $heading }}</h2>
        @endif
        @if ($section['imageUrl'])
            <img class="website-content-image" src="{{ $section['imageUrl'] }}" alt="{{ $section['imageAlt'] ?: 'Page image' }}">
        @else
            <div class="website-content-image-placeholder"></div>
        @endif
        @foreach (array_filter(array_map('trim', $bodyParagraphs)) as $paragraph)
            <p>{{ $paragraph }}</p>
        @endforeach
    @elseif ($section['type'] === 'features')
        @if ($heading !== '')
            <h2>{{ $heading }}</h2>
        @endif
        @foreach (array_filter(array_map('trim', $bodyParagraphs)) as $paragraph)
            <p>{{ $paragraph }}</p>
        @endforeach
        @if (count($section['items']) > 0)
            <ul>
                @foreach ($section['items'] as $index => $item)
                    @if ($item !== '')
                        <li @if (! empty($section['itemBackgroundImageUrls'][$index])) style="background-image:linear-gradient(rgba(255,255,255,.82),rgba(255,255,255,.82)),url(&quot;{{ $section['itemBackgroundImageUrls'][$index] }}&quot;);background-position:center;background-size:cover" @endif>
                            {{ $item }}
                        </li>
                    @endif
                @endforeach
            </ul>
        @endif
    @elseif ($section['type'] === 'callToAction')
        <div>
            <h2>{{ $heading }}</h2>
            @foreach (array_filter(array_map('trim', $bodyParagraphs)) as $paragraph)
                <p>{{ $paragraph }}</p>
            @endforeach
        </div>
        @if ($section['buttonText'] !== '')
            @if ($section['buttonUrl'])
                <a class="website-content-section-button" href="{{ $publicPath($section['buttonUrl']) }}">{{ $section['buttonText'] }}</a>
            @else
                <span class="website-content-section-button">{{ $section['buttonText'] }}</span>
            @endif
        @endif
    @elseif ($section['type'] === 'columns')
        @if ($heading !== '')
            <h2>{{ $heading }}</h2>
        @endif
        @foreach (array_filter(array_map('trim', $bodyParagraphs)) as $paragraph)
            <p>{{ $paragraph }}</p>
        @endforeach
        <div class="website-content-columns website-content-columns-{{ count($section['columns']) }}">
            @foreach ($section['columns'] as $column)
                <div class="website-content-column" @if ($column['backgroundImageUrl']) style="background-image:linear-gradient(rgba(255,255,255,.82),rgba(255,255,255,.82)),url(&quot;{{ $column['backgroundImageUrl'] }}&quot;);background-position:center;background-size:cover" @endif>
                    @if ($column['heading'] !== '')
                        <h3>{{ $column['heading'] }}</h3>
                    @endif
                    @foreach (array_filter(array_map('trim', preg_split('/\n\s*\n/', trim($column['body'])) ?: [])) as $paragraph)
                        <p>{{ $paragraph }}</p>
                    @endforeach
                </div>
            @endforeach
        </div>
    @endif
</section>
