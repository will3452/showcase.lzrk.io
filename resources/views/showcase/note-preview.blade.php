@php($notePayload = $note->publishedRevision->payload)
<article class="note-preview{{ $pinned ? ' note-preview-pinned' : '' }}">
    <div class="note-meta">
        @if ($pinned)
            <span>Pinned</span>
        @endif
        @if ($note->first_published_at)
            <time datetime="{{ $note->first_published_at->toDateString() }}">{{ $note->first_published_at->format('M j, Y') }}</time>
        @endif
    </div>
    <h3><a href="{{ route('showcase.note', $note->slug) }}">{{ $notePayload['title'] }}</a></h3>
    @if (filled($notePayload['summary'] ?? null))
        <p>{{ $notePayload['summary'] }}</p>
    @endif
</article>
