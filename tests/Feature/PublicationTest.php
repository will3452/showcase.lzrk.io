<?php

namespace Tests\Feature;

use App\Models\ContentEntry;
use App\Models\User;
use App\Services\ContentPublisher;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PublicationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_revision_stays_private_until_published_and_old_publications_are_restorable(): void
    {
        $this->withoutVite();
        $publisher = app(ContentPublisher::class);
        $note = $this->note('first-note', 'Original text');
        $url = route('showcase.note', $note->slug);

        $this->get($url)->assertNotFound();
        $original = $publisher->publish($note);
        $this->get($url)->assertOk()->assertSeeText('Original text');

        $note->update(['draft' => [...$note->draft, 'body' => 'Revised text']]);
        $this->get($url)->assertOk()->assertSeeText('Original text')->assertDontSeeText('Revised text');
        $this->get(route('showcase.preview', $note))->assertForbidden();

        $this->actingAs(User::factory()->create())->get(route('showcase.preview', $note))->assertForbidden();
        $this->actingAs(User::factory()->create(['is_owner' => true]))
            ->get(route('showcase.preview', $note))->assertOk()->assertSeeText('Revised text');

        $publisher->publish($note);
        $this->get($url)->assertOk()->assertSeeText('Revised text')->assertDontSeeText('Original text');

        $publisher->restoreAsDraft($note, $original);
        $this->get($url)->assertOk()->assertSeeText('Revised text');
        $publisher->publish($note);
        $this->get($url)->assertOk()->assertSeeText('Original text');
        $this->assertSame(3, $note->revisions()->count());

        $publisher->unpublish($note);
        $this->get($url)->assertNotFound();
        $this->assertSame(3, $note->revisions()->count());
    }

    public function test_pinning_uses_the_published_category_and_does_not_duplicate_the_latest_note(): void
    {
        $this->withoutVite();
        $publisher = app(ContentPublisher::class);
        $pinned = $this->note('pinned-note', 'Pinned note body');
        $this->freezeTime();
        $publisher->publish($pinned);
        $this->travel(1)->hour();
        $latest = $this->note('latest-note', 'Latest note body');
        $publisher->publish($latest);
        $publisher->pin($pinned);

        $this->get(route('showcase.home'))->assertOk()->assertSeeTextInOrder(['Pinned Note', 'Latest Note']);
        $this->assertSame(1, substr_count($this->get(route('showcase.home'))->getContent(), 'Pinned Note'));

        $pinned->update(['draft' => [...$pinned->draft, 'category' => 'learning']]);
        $this->assertSame($pinned->id, $publisher->pinnedNoteId());
        $publisher->publish($pinned);
        $this->assertNull($publisher->pinnedNoteId());

        $this->expectException(ValidationException::class);
        $publisher->pin($pinned);
    }

    public function test_a_restored_resume_version_selects_its_original_pdf(): void
    {
        Storage::fake('local');
        $publisher = app(ContentPublisher::class);
        $firstPath = 'showcase/resumes/first.pdf';
        $secondPath = 'showcase/resumes/second.pdf';
        Storage::disk('local')->put($firstPath, '%PDF-1.4 first');
        Storage::disk('local')->put($secondPath, '%PDF-1.4 second');
        $resume = ContentEntry::query()->create([
            'kind' => 'resume', 'slug' => 'resume', 'draft' => ['title' => 'Résumé', 'body' => 'Original résumé', 'pdf_path' => $firstPath],
        ]);

        $first = $publisher->publish($resume);
        $firstUrl = route('showcase.asset', [$resume, $first, 'pdf']);
        $resume->update(['draft' => [...$resume->draft, 'pdf_path' => $secondPath]]);

        $this->get($firstUrl)->assertOk()->assertDownload('William Galas Resume.pdf')->assertStreamedContent('%PDF-1.4 first');
        $this->get(route('showcase.preview.asset', [$resume, 'pdf']))->assertForbidden();

        $second = $publisher->publish($resume);
        $this->get($firstUrl)->assertNotFound();
        $this->get(route('showcase.asset', [$resume, $second, 'pdf']))->assertStreamedContent('%PDF-1.4 second');

        $publisher->restoreAsDraft($resume, $first);
        $restored = $publisher->publish($resume);
        $this->get(route('showcase.asset', [$resume, $restored, 'pdf']))->assertStreamedContent('%PDF-1.4 first');
    }

    public function test_public_project_and_markdown_links_open_a_new_tab_for_other_hosts(): void
    {
        $this->withoutVite();
        $work = ContentEntry::query()->create([
            'kind' => 'work',
            'slug' => 'solar-project',
            'draft' => [
                'title' => 'Solar project',
                'summary' => 'A featured project.',
                'url' => 'https://solar.lzrk.io/',
                'body' => '[Documentation](https://example.com/docs) · [Notes](https://SHOWCASE.lzrk.io/notes) · [Contact](/#contact) · [Email](mailto:hello@example.com)',
            ],
        ]);
        $publisher = app(ContentPublisher::class);
        $publisher->publish($work);

        $page = $this->get('https://showcase.lzrk.io/work/solar-project')->assertOk();
        $document = new DOMDocument;
        $document->loadHTML($page->getContent(), LIBXML_NOERROR);
        $links = new DOMXPath($document);

        foreach (['https://solar.lzrk.io/', 'https://example.com/docs'] as $url) {
            $this->assertCount(1, $links->query('//a[@href="'.$url.'" and @target="_blank" and @rel="noopener noreferrer"]'));
        }

        foreach (['https://SHOWCASE.lzrk.io/notes', '/#contact', 'mailto:hello@example.com'] as $url) {
            $this->assertCount(1, $links->query('//a[@href="'.$url.'" and not(@target)]'));
        }
    }

    private function note(string $slug, string $body): ContentEntry
    {
        return ContentEntry::query()->create([
            'kind' => 'note',
            'slug' => $slug,
            'draft' => [
                'title' => str($slug)->replace('-', ' ')->title()->toString(),
                'summary' => 'A short note preview.',
                'body' => $body,
                'category' => 'agentic-development',
            ],
        ]);
    }
}
