<?php

namespace App\Http\Controllers;

use App\Models\ContentEntry;
use App\Services\ContentPublisher;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ShowcaseController extends Controller
{
    public function home(ContentPublisher $publisher): View
    {
        $entries = $this->publishedEntries()
            ->orderByDesc('first_published_at')
            ->orderByDesc('id')
            ->get();
        $profile = $entries->firstWhere('kind', 'profile')?->publishedRevision->payload ?? [];
        $availability = $entries->firstWhere('kind', 'availability')?->publishedRevision->payload ?? [];
        $notes = $entries->where('kind', 'note');
        $pinnedNoteId = $publisher->pinnedNoteId();
        $pinnedNote = $notes->first(
            fn (ContentEntry $note): bool => $note->getKey() === $pinnedNoteId
                && ($note->publishedRevision->payload['category'] ?? null) === 'agentic-development'
        );
        $latestNotes = $notes->reject(fn (ContentEntry $note): bool => $note->is($pinnedNote));

        return view('showcase.home', [
            'siteName' => $profile['title'] ?? 'William Galas',
            'profile' => $profile,
            'availability' => $availability,
            'resume' => $entries->firstWhere('kind', 'resume'),
            'awards' => $entries->where('kind', 'award'),
            'works' => $entries->where('kind', 'work')
                ->sortBy(fn (ContentEntry $entry): int => (int) ($entry->publishedRevision->payload['sort_order'] ?? 0)),
            'pinnedNote' => $pinnedNote,
            'latestNotes' => $latestNotes->take(4),
            'hasMoreNotes' => $latestNotes->count() > 4,
            'pageDescription' => $profile['body'] ?? null,
            'canonical' => route('showcase.home'),
        ]);
    }

    public function work(string $slug): View
    {
        return $this->publishedDetail('work', $slug, 'showcase.work');
    }

    public function note(string $slug): View
    {
        return $this->publishedDetail('note', $slug, 'showcase.note');
    }

    public function notes(): View
    {
        $notes = $this->publishedEntries()->where('kind', 'note')
            ->orderByDesc('first_published_at')
            ->orderByDesc('id')
            ->paginate(12);

        return view('showcase.notes', [
            'siteName' => $this->siteName(),
            'notes' => $notes,
            'pageTitle' => 'Notes & interests',
        ]);
    }

    public function preview(Request $request, int $entry): Response
    {
        $this->authorizePreview($request);
        $record = ContentEntry::query()->findOrFail($entry);

        return response()->view('showcase.entry', [
            'entry' => $record,
            'payload' => $record->draft ?? [],
            'siteName' => $this->siteName(),
            'pageTitle' => 'Draft preview',
            'isPreview' => true,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function asset(ContentEntry $entry, int $revision, string $asset): StreamedResponse
    {
        $published = $entry->publishedRevision;

        abort_unless($published && (int) $published->getKey() === $revision, 404);

        return $this->streamAsset($published->payload, $asset);
    }

    public function previewAsset(Request $request, int $entry, string $asset): StreamedResponse
    {
        $this->authorizePreview($request);
        $record = ContentEntry::query()->findOrFail($entry);

        return $this->streamAsset($record->draft ?? [], $asset);
    }

    private function publishedDetail(string $kind, string $slug, string $route): View
    {
        $entry = $this->publishedEntries()->where('kind', $kind)->where('slug', $slug)->firstOrFail();
        $payload = $entry->publishedRevision->payload;

        return view('showcase.entry', [
            'entry' => $entry,
            'payload' => $payload,
            'siteName' => $this->siteName(),
            'pageTitle' => $payload['title'] ?? null,
            'pageDescription' => $payload['summary'] ?? null,
            'canonical' => route($route, $entry->slug),
            'isPreview' => false,
        ]);
    }

    private function siteName(): string
    {
        return $this->publishedEntries()->where('kind', 'profile')->first()
            ?->publishedRevision->payload['title'] ?? 'William Galas';
    }

    private function publishedEntries(): Builder
    {
        return ContentEntry::query()->whereNotNull('published_revision_id')->with('publishedRevision');
    }

    private function authorizePreview(Request $request): void
    {
        abort_unless($request->user()?->is_owner, 403);
    }

    private function streamAsset(array $payload, string $asset): StreamedResponse
    {
        $path = $payload[$asset.'_path'] ?? null;
        $disk = Storage::disk('local');
        $directory = $asset === 'pdf' ? 'showcase/resumes' : 'showcase/screenshots';

        abort_unless(is_string($path) && dirname($path) === $directory && $disk->exists($path), 404);

        $headers = [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($asset === 'pdf') {
            return $disk->download($path, 'William Galas Resume.pdf', [
                ...$headers,
                'Content-Type' => 'application/pdf',
            ]);
        }

        $mime = $disk->mimeType($path);
        abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif'], true), 404);

        return $disk->response($path, headers: [...$headers, 'Content-Type' => $mime]);
    }
}
