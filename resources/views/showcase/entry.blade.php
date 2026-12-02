@extends('layouts.showcase')

@use('App\Support\ShowcaseLinks')

@section('content')
    @php
        $assetParameters = ['entry' => $entry];
        if (! $isPreview) {
            $assetParameters['revision'] = $entry->publishedRevision;
        }
        $assetRoute = $isPreview ? 'showcase.preview.asset' : 'showcase.asset';
    @endphp
    <article class="entry-page">
        @if ($isPreview)
            <p class="preview-label" role="status">Draft preview</p>
        @else
            <a class="text-link back-link" href="{{ $entry->kind === 'note' ? route('showcase.notes') : route('showcase.home').'#work' }}">
                {{ $entry->kind === 'note' ? 'All notes' : 'Selected work' }}
            </a>
        @endif

        <h1>{{ $payload['title'] ?? 'Untitled draft' }}</h1>

        @if ($entry->kind === 'note' && $entry->first_published_at)
            <time class="entry-meta" datetime="{{ $entry->first_published_at->toDateString() }}">{{ $entry->first_published_at->format('M j, Y') }}</time>
        @elseif (filled($payload['role'] ?? null))
            <p class="entry-meta">{{ $payload['role'] }}</p>
        @endif

        @if (filled($payload['summary'] ?? null))
            <p class="entry-summary">{{ $payload['summary'] }}</p>
        @endif

        @if (filled($payload['image_path'] ?? null))
            <img class="entry-image" src="{{ route($assetRoute, [...$assetParameters, 'asset' => 'image']) }}"
                alt="{{ $payload['image_alt'] ?? $payload['title'] ?? '' }}">
        @endif

        @if (filled($payload['body'] ?? null))
            <div class="prose entry-copy">
                {{ ShowcaseLinks::markdown($payload['body']) }}
            </div>
        @endif

        @if (filled($payload['url'] ?? null))
            <p class="entry-action"><x-showcase-link class="text-link" :href="$payload['url']">Visit project</x-showcase-link></p>
        @endif

        @if (filled($payload['pdf_path'] ?? null))
            <p class="entry-action"><a class="text-link" href="{{ route($assetRoute, [...$assetParameters, 'asset' => 'pdf']) }}">Download résumé (PDF)</a></p>
        @endif
    </article>
@endsection
