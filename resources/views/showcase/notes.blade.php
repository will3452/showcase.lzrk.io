@extends('layouts.showcase')

@section('content')
    <section class="entry-page archive" aria-labelledby="notes-heading">
        <a class="text-link back-link" href="{{ route('showcase.home') }}">Back to the showcase</a>
        <h1 id="notes-heading">Notes &amp; interests</h1>
        <p class="entry-summary">What I’m learning and trying next</p>

        @forelse ($notes as $note)
            @include('showcase.note-preview', ['note' => $note, 'heading' => 'h2'])
        @empty
            <p>No notes have been published yet.</p>
        @endforelse

        @if ($notes->hasPages())
            <nav class="archive-pagination" aria-label="Notes pages">
                @if ($notes->previousPageUrl())
                    <a class="text-link" href="{{ $notes->previousPageUrl() }}" rel="prev">Newer notes</a>
                @endif
                @if ($notes->nextPageUrl())
                    <a class="text-link" href="{{ $notes->nextPageUrl() }}" rel="next">Older notes</a>
                @endif
            </nav>
        @endif
    </section>
@endsection
