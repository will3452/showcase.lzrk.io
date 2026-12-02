@php($notePayload = $note->publishedRevision->payload)
<article class="note-preview">
    @if ($note->first_published_at)
        <time class="note-meta" datetime="{{ $note->first_published_at->toDateString() }}">{{ $note->first_published_at->format('M j, Y') }}</time>
    @endif
    <{{ $heading }} class="note-title">
        <a class="text-link" href="{{ route('showcase.note', $note->slug) }}">{{ $notePayload['title'] }}</a>
    </{{ $heading }}>
    @if (filled($notePayload['summary'] ?? null))
        <p>{{ $notePayload['summary'] }}</p>
    @endif
</article>
