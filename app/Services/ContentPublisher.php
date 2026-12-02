<?php

namespace App\Services;

use App\Models\ContentEntry;
use App\Models\ContentRevision;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ContentPublisher
{
    public function publish(ContentEntry $entry): ContentRevision
    {
        return DB::transaction(function () use ($entry): ContentRevision {
            $current = $this->lock($entry);
            $draft = $current->draft ?? [];

            if ($current->publishedRevision?->payload === $draft) {
                return $current->publishedRevision;
            }

            $this->validateDraft($current, $draft);

            $revision = $current->revisions()->create([
                'payload' => $draft,
                'published_at' => now(),
            ]);

            $current->forceFill([
                'published_revision_id' => $revision->id,
                'first_published_at' => $current->first_published_at ?? $revision->published_at,
            ])->save();

            if (($draft['category'] ?? null) !== 'agentic-development') {
                $this->unpin($current);
            }

            return $revision;
        });
    }

    public function unpublish(ContentEntry $entry): void
    {
        DB::transaction(function () use ($entry): void {
            $current = $this->lock($entry);
            $current->forceFill(['published_revision_id' => null])->save();
            $this->unpin($current);
        });
    }

    public function restoreAsDraft(ContentEntry $entry, ContentRevision $revision): void
    {
        DB::transaction(function () use ($entry, $revision): void {
            $current = $this->lock($entry);
            $savedRevision = $current->revisions()->findOrFail($revision->getKey());
            $current->update(['draft' => $savedRevision->payload]);
        });
    }

    public function pin(ContentEntry $entry): void
    {
        DB::transaction(function () use ($entry): void {
            $current = $this->lock($entry);

            if ($current->kind !== 'note' || ($current->publishedRevision?->payload['category'] ?? null) !== 'agentic-development') {
                throw ValidationException::withMessages(['draft.category' => 'Publish an agentic development note before pinning it.']);
            }

            $this->settings()->update(['pinned_note_id' => $current->id]);
        });
    }

    public function unpin(ContentEntry $entry): void
    {
        $this->settings()->where('pinned_note_id', $entry->id)->update(['pinned_note_id' => null]);
    }

    public function pinnedNoteId(): ?int
    {
        $id = $this->settings()->value('pinned_note_id');

        return $id === null ? null : (int) $id;
    }

    private function lock(ContentEntry $entry): ContentEntry
    {
        return ContentEntry::query()->lockForUpdate()->findOrFail($entry->getKey());
    }

    private function settings(): Builder
    {
        return DB::table('showcase_settings')->where('id', 1);
    }

    private function validateDraft(ContentEntry $entry, array $draft): void
    {
        $validator = Validator::make($draft, [
            'title' => ['required', 'string', 'max:160'],
            'summary' => [Rule::requiredIf(in_array($entry->kind, ['work', 'note', 'availability'], true)), 'nullable', 'string', 'max:500'],
            'body' => [Rule::requiredIf(in_array($entry->kind, ['work', 'note', 'resume', 'profile'], true)), 'nullable', 'string', 'max:50000'],
            'category' => [Rule::requiredIf($entry->kind === 'note'), 'nullable', Rule::in(array_keys(ContentEntry::NOTE_CATEGORIES))],
            'role' => ['nullable', 'string', 'max:160'],
            'url' => ['nullable', 'url:http,https', 'max:2048'],
            'contact_url' => ['nullable', 'url:http,https', 'max:2048'],
        ]);

        if ($validator->fails()) {
            $messages = [];

            foreach ($validator->errors()->messages() as $field => $errors) {
                $messages['draft.'.$field] = $errors;
            }

            throw ValidationException::withMessages($messages);
        }

        foreach (['image_path' => 'showcase/screenshots/', 'pdf_path' => 'showcase/resumes/'] as $field => $directory) {
            $path = $draft[$field] ?? null;

            if ($path !== null && (! is_string($path) || ! str_starts_with($path, $directory) || ! Storage::disk('local')->exists($path))) {
                throw ValidationException::withMessages(['draft.'.$field => 'The attachment is unavailable. Upload it again before publishing.']);
            }
        }
    }
}
