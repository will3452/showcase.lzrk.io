@extends('layouts.showcase')

@section('content')
    <section class="hero" aria-labelledby="showcase-title">
        <div class="hero-copy">
            <h1 id="showcase-title">{{ $siteName }}</h1>
            @if (filled($profile['role'] ?? null))
                <p class="hero-role">{{ $profile['role'] }}</p>
            @endif
            @if (filled($profile['summary'] ?? null))
                <h2 class="hero-focus">{{ $profile['summary'] }}</h2>
            @endif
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
        </div>

        <figure class="workflow">
            <figcaption>How I work with<br class="workflow-break"> coding agents</figcaption>
            <ol role="list" aria-label="My coding workflow">
                <li>Delegate a small change</li>
                <li>Review the diff</li>
                <li>Run the tests</li>
                <li>Try the workflow</li>
                <li>Merge</li>
            </ol>
        </figure>
    </section>

    <section id="work" class="work-section" aria-labelledby="work-heading">
        <h2 id="work-heading">Selected work</h2>
        @if ($works->isNotEmpty())
            <ul class="work-list">
                @foreach ($works as $entry)
                    @php($work = $entry->publishedRevision->payload)
                    <li>
                        <a class="work-row" href="{{ route('showcase.work', $entry->slug) }}">
                            <span class="work-title">{{ $work['title'] }}</span>
                            <span class="work-summary">{{ $work['summary'] ?? '' }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <div class="supporting-sections">
        <section id="resume" aria-labelledby="resume-heading">
            <h2 id="resume-heading">Résumé &amp; recognition</h2>
            @if ($awards->isNotEmpty())
                <ul class="award-list">
                    @foreach ($awards as $entry)
                        @php($award = $entry->publishedRevision->payload)
                        <li>
                            @if (filled($award['url'] ?? null))
                                <a class="award-title text-link" href="{{ $award['url'] }}">{{ $award['title'] }}</a>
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
                        {!! Str::markdown($resumePayload['body'], ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}
                    </div>
                @elseif (filled($resumePayload['summary'] ?? null))
                    <p class="resume-copy">{{ $resumePayload['summary'] }}</p>
                @endif
            @endif
        </section>

        <section id="notes" aria-labelledby="notes-heading">
            <h2 id="notes-heading">Notes &amp; interests</h2>
            <p class="section-description">What I’m learning and trying next</p>

            @if ($pinnedNote)
                @include('showcase.note-preview', ['note' => $pinnedNote, 'pinned' => true])
            @endif

            @foreach ($latestNotes as $note)
                @include('showcase.note-preview', ['note' => $note, 'pinned' => false])
            @endforeach

            @if ($hasMoreNotes)
                <a class="text-link all-notes" href="{{ route('showcase.notes') }}">All notes</a>
            @endif
        </section>
    </div>

    @include('showcase.contact')
@endsection
