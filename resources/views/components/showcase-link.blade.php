@props(['href'])

<a href="{{ $href }}" {{ $attributes }}
    @if (\App\Support\ShowcaseLinks::isExternal($href)) target="_blank" rel="noopener noreferrer" @endif
>{{ $slot }}</a>
