<?php

namespace Tests\Feature;

use App\Filament\Resources\Content\Pages\CreateContent;
use App\Filament\Resources\Content\Pages\EditContent;
use App\Filament\Resources\Content\RelationManagers\VersionHistory;
use App\Models\ContentEntry;
use App\Models\User;
use App\Services\ContentPublisher;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class AdminContentTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_manage_the_publication_lifecycle_from_the_dashboard(): void
    {
        $this->actingAs(User::factory()->create(['is_owner' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(CreateContent::class)
            ->fillForm([
                'kind' => 'note',
                'draft.title' => 'My agent workflow',
                'draft.summary' => 'Notes on reviewing small changes.',
                'draft.body' => 'Review the diff and run the tests.',
                'draft.category' => 'agentic-development',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $entry = ContentEntry::query()->where('slug', 'my-agent-workflow')->sole();
        $this->assertNull($entry->published_revision_id);

        Livewire::test(EditContent::class, ['record' => $entry->getKey()])
            ->callAction('publish')
            ->assertHasNoActionErrors()
            ->callAction('pin')
            ->assertHasNoActionErrors()
            ->fillForm(['draft.title' => 'Working with coding agents'])
            ->call('save')
            ->assertHasNoFormErrors();

        $firstVersion = $entry->refresh()->publishedRevision;
        $this->assertSame($entry->getKey(), app(ContentPublisher::class)->pinnedNoteId());
        $this->assertSame('Working with coding agents', $entry->draft['title']);
        $this->assertSame('My agent workflow', $firstVersion->payload['title']);

        Livewire::test(EditContent::class, ['record' => $entry->getKey()])
            ->callAction('publish')
            ->assertHasNoActionErrors();

        $this->assertSame('Working with coding agents', $entry->refresh()->publishedRevision->payload['title']);

        Livewire::test(VersionHistory::class, ['ownerRecord' => $entry, 'pageClass' => EditContent::class])
            ->callAction(TestAction::make('restore')->table($firstVersion))
            ->assertHasNoActionErrors();

        $entry->refresh();
        $this->assertSame('My agent workflow', $entry->draft['title']);
        $this->assertSame('Working with coding agents', $entry->publishedRevision->payload['title']);
        $this->assertSame('my-agent-workflow', $entry->slug);
        $this->assertSame(2, $entry->revisions()->count());
    }

    public function test_editing_the_resume_keeps_the_published_pdf_available_for_restoration(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['is_owner' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $original = 'showcase/resumes/original.pdf';
        Storage::disk('local')->put($original, '%PDF-1.4 original');
        $resume = ContentEntry::query()->create([
            'kind' => 'resume',
            'slug' => 'resume',
            'draft' => ['title' => 'Résumé', 'body' => 'Current résumé.', 'pdf_path' => $original],
        ]);
        app(ContentPublisher::class)->publish($resume);

        $editor = Livewire::test(EditContent::class, ['record' => $resume->getKey()]);
        $file = $editor->instance()->getSchema('form')->getComponent('draft.pdf_path');
        $this->assertSame(
            route('showcase.preview.asset', ['entry' => $resume, 'asset' => 'pdf']),
            collect($file->getUploadedFiles())->first()['url'],
        );

        $editor
            ->set('data.draft.pdf_path', [])
            ->set('data.draft.pdf_path.new', UploadedFile::fake()->createWithContent('updated.pdf', '%PDF-1.4 updated'))
            ->call('save')
            ->assertHasNoFormErrors();

        $resume->refresh();
        $this->assertNotSame($original, $resume->draft['pdf_path']);
        $this->assertSame($original, $resume->publishedRevision->payload['pdf_path']);
        Storage::disk('local')->assertExists([$original, $resume->draft['pdf_path']]);
    }
}
