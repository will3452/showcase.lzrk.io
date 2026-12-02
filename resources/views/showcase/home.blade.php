@extends('layouts.showcase')

@use('App\Support\ShowcaseLinks')

@section('content')
    <section class="hero" aria-labelledby="showcase-title">
        @php($heroTitle = $profile['summary'] ?? null)
        <h1 id="showcase-title">{{ filled($heroTitle) ? $heroTitle : $siteName }}</h1>
        @if (filled($profile['body'] ?? null))
            <p class="hero-description">{{ $profile['body'] }}</p>
        @endif

        <div class="hero-actions">
            @if ($resume || $awards->isNotEmpty())
                <a class="button" href="#resume">View résumé</a>
            @endif
            <a class="text-link" href="#contact">Contact</a>
        </div>

        @if (filled($availabilityText = $availability['summary'] ?? $availability['body'] ?? $availability['title'] ?? null))
            <p class="availability">{{ $availabilityText }}</p>
        @endif
    </section>

    @if ($pinnedNote)
        @php($pinned = $pinnedNote->publishedRevision->payload)
        <section id="notes" class="pinned-section" aria-label="Pinned note">
            <div class="note-meta">
                @if ($pinnedNote->first_published_at)
                    <time datetime="{{ $pinnedNote->first_published_at->toDateString() }}">{{ $pinnedNote->first_published_at->format('M j, Y') }}</time>
                @endif
                <span>Pinned note</span>
            </div>
            <a class="pinned-note-link" href="{{ route('showcase.note', $pinnedNote->slug) }}" aria-labelledby="pinned-note-title">
                <h2 id="pinned-note-title" class="pinned-note-title text-link">{{ $pinned['title'] }}</h2>
                @if (filled($pinned['summary'] ?? null))
                    <p>{{ $pinned['summary'] }}</p>
                @endif
                <span class="pinned-note-cta text-link">Read the note <span class="link-arrow" aria-hidden="true"></span></span>
            </a>
        </section>
    @endif

    <section id="work" class="page-section work-section" aria-labelledby="work-heading">
        <h2 id="work-heading">Selected work</h2>
        @if ($works->isNotEmpty())
            <ul class="work-list" role="list">
                @foreach ($works as $entry)
                    @php($work = $entry->publishedRevision->payload)
                    <li>
                        <a class="work-row" href="{{ route('showcase.work', $entry->slug) }}">
                            <span class="text-link work-title">{{ $work['title'] }}</span>
                            <span class="work-summary">{{ $work['summary'] ?? '' }}</span>
                            <span class="link-arrow" aria-hidden="true"></span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <section id="{{ $pinnedNote ? 'latest-notes' : 'notes' }}" class="page-section" aria-labelledby="notes-heading">
        <h2 id="notes-heading">Notes &amp; interests</h2>
        <p class="section-description">What I’m learning and trying next</p>

        @foreach ($latestNotes as $note)
            @include('showcase.note-preview', ['note' => $note, 'heading' => 'h3'])
        @endforeach

        @if ($hasMoreNotes || ($pinnedNote && $latestNotes->isEmpty()))
            <a class="text-link all-notes" href="{{ route('showcase.notes') }}">All notes</a>
        @endif
    </section>

    <section id="resume" class="page-section" aria-labelledby="resume-heading">
        <h2 id="resume-heading">Résumé &amp; recognition</h2>
        @if ($awards->isNotEmpty())
            <ul class="award-list" role="list">
                @foreach ($awards as $entry)
                    @php($award = $entry->publishedRevision->payload)
                    <li>
                        @if (filled($award['url'] ?? null))
                            <x-showcase-link class="text-link award-title" :href="$award['url']">{{ $award['title'] }}</x-showcase-link>
                        @else
                            <p class="award-title">{{ $award['title'] }}</p>
                        @endif
                        @if (filled($award['summary'] ?? null))
                            <p class="award-summary">{{ $award['summary'] }}</p>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($resume)
            @php($resumePayload = $resume->publishedRevision->payload)
            @if (filled($resumePayload['pdf_path'] ?? null))
                <a class="text-link resume-download" href="{{ route('showcase.asset', ['entry' => $resume, 'revision' => $resume->publishedRevision, 'asset' => 'pdf']) }}">Download résumé (PDF)</a>
            @endif
            @if (filled($resumePayload['body'] ?? null))
                <div class="prose resume-copy">
                    {{ ShowcaseLinks::markdown($resumePayload['body']) }}
                </div>
            @elseif (filled($resumePayload['summary'] ?? null))
                <p class="resume-copy">{{ $resumePayload['summary'] }}</p>
            @endif
        @endif
    </section>

    @include('showcase.contact')
@endsection
