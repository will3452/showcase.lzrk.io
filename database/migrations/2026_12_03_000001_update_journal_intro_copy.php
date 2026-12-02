<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $this->revise('profile', 'profile', [
                'summary' => 'Exploring agentic development',
                'body' => 'I build full-stack applications and design backend systems. I’m curious about where coding agents fit into the work.',
            ], [
                'summary' => 'I build software that solves real problems',
                'body' => 'Full-stack development, systems architecture, and hands-on work with coding agents.',
            ]);

            $this->revise('note', 'working-with-coding-agents', [
                'summary' => 'My workflow for delegating small changes and checking them before merging.',
            ], [
                'summary' => 'I review the diff, run the tests, and try the affected workflow myself before merging.',
            ]);
        });
    }

    public function down(): void
    {
        // Published versions can be restored from the owner dashboard. Retain them on rollback.
    }

    private function revise(string $kind, string $slug, array $legacy, array $replacement): void
    {
        $entry = DB::table('content_entries')
            ->where('kind', $kind)
            ->where('slug', $slug)
            ->whereNotNull('published_revision_id')
            ->lockForUpdate()
            ->first();

        if ($entry === null) {
            return;
        }

        $revision = DB::table('content_revisions')
            ->where('id', $entry->published_revision_id)
            ->where('content_entry_id', $entry->id)
            ->first();

        if ($revision === null) {
            return;
        }

        $payload = json_decode($revision->payload, true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($payload)) {
            return;
        }

        foreach ($legacy as $field => $value) {
            if (($payload[$field] ?? null) !== $value) {
                return;
            }
        }

        $newPayload = json_encode(array_replace($payload, $replacement), JSON_THROW_ON_ERROR);
        $publishedAt = now();
        $revisionId = DB::table('content_revisions')->insertGetId([
            'content_entry_id' => $entry->id,
            'payload' => $newPayload,
            'published_at' => $publishedAt,
        ]);

        $changes = ['published_revision_id' => $revisionId, 'updated_at' => $publishedAt];

        if (json_decode($entry->draft ?? 'null', true, flags: JSON_THROW_ON_ERROR) === $payload) {
            $changes['draft'] = $newPayload;
        }

        DB::table('content_entries')->where('id', $entry->id)->update($changes);
    }
};
