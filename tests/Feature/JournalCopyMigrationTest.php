<?php

namespace Tests\Feature;

use App\Models\ContentEntry;
use App\Services\ContentPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class JournalCopyMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const LEGACY_PROFILE = [
        'title' => 'William Galas',
        'role' => 'Software Developer · Systems Architecture',
        'summary' => 'Exploring agentic development',
        'body' => 'I build full-stack applications and design backend systems. I’m curious about where coding agents fit into the work.',
        'contact_url' => 'https://example.com/contact',
    ];

    private const LEGACY_NOTE = [
        'title' => 'How I work with coding agents',
        'summary' => 'My workflow for delegating small changes and checking them before merging.',
        'category' => 'agentic-development',
        'body' => 'I use coding agents for bug fixes and small features. I give the agent a focused task, review the diff, run the tests, and try the affected workflow myself before merging. I’m exploring where this workflow fits into the way I build software.',
    ];

    public function test_existing_publications_get_new_revisions_while_independent_drafts_are_preserved(): void
    {
        $this->travel(-1)->days();
        $profile = $this->publishEntry('profile', 'profile', self::LEGACY_PROFILE);
        $note = $this->publishEntry('note', 'working-with-coding-agents', self::LEGACY_NOTE);
        app(ContentPublisher::class)->pin($note);
        $profileFirstPublishedAt = $profile->first_published_at;
        $noteFirstPublishedAt = $note->first_published_at;
        $this->travelBack();

        $profileOriginal = $profile->publishedRevision;
        $noteOriginal = $note->publishedRevision;
        $ownerDraft = array_replace(self::LEGACY_NOTE, ['body' => 'An independent draft revision.']);
        $note->update(['draft' => $ownerDraft]);

        $migration = require database_path('migrations/2026_12_03_000001_update_journal_intro_copy.php');
        $migration->up();
        $migration->down();
        $migration->up();

        $profile->refresh();
        $profileCopy = array_replace(self::LEGACY_PROFILE, [
            'summary' => 'I build software that solves real problems',
            'body' => 'Full-stack development, systems architecture, and hands-on work with coding agents.',
        ]);
        $this->assertSame('profile', $profile->slug);
        $this->assertSame($profileCopy, $profile->publishedRevision->payload);
        $this->assertSame($profileCopy, $profile->draft);
        $this->assertEquals($profileFirstPublishedAt, $profile->first_published_at);
        $this->assertSame(self::LEGACY_PROFILE, $profileOriginal->fresh()->payload);
        $this->assertSame(2, $profile->revisions()->count());

        $note->refresh();
        $this->assertSame('working-with-coding-agents', $note->slug);
        $this->assertSame(array_replace(self::LEGACY_NOTE, [
            'summary' => 'I review the diff, run the tests, and try the affected workflow myself before merging.',
        ]), $note->publishedRevision->payload);
        $this->assertSame($ownerDraft, $note->draft);
        $this->assertEquals($noteFirstPublishedAt, $note->first_published_at);
        $this->assertSame(self::LEGACY_NOTE, $noteOriginal->fresh()->payload);
        $this->assertSame(2, $note->revisions()->count());
        $this->assertSame($note->id, app(ContentPublisher::class)->pinnedNoteId());
    }

    public function test_custom_published_copy_and_other_slugs_are_preserved(): void
    {
        $profile = $this->publishEntry('profile', 'profile', array_replace(self::LEGACY_PROFILE, ['body' => 'My own introduction.']));
        $note = $this->publishEntry('note', 'working-with-coding-agents', array_replace(self::LEGACY_NOTE, ['summary' => 'My own preview.']));
        $other = $this->publishEntry('note', 'another-note', self::LEGACY_NOTE);

        $migration = require database_path('migrations/2026_12_03_000001_update_journal_intro_copy.php');
        $migration->up();

        foreach ([$profile, $note, $other] as $entry) {
            $publishedId = $entry->published_revision_id;
            $draft = $entry->draft;

            $this->assertSame($publishedId, $entry->fresh()->published_revision_id);
            $this->assertSame($draft, $entry->fresh()->draft);
            $this->assertSame(1, $entry->revisions()->count());
        }
    }

    private function publishEntry(string $kind, string $slug, array $payload): ContentEntry
    {
        $entry = ContentEntry::query()->create(['kind' => $kind, 'slug' => $slug, 'draft' => $payload]);
        app(ContentPublisher::class)->publish($entry);

        return $entry->refresh();
    }
}
