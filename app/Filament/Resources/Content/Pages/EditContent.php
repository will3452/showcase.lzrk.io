<?php

namespace App\Filament\Resources\Content\Pages;

use App\Filament\Resources\Content\ContentEntryResource;
use App\Services\ContentPublisher;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;

class EditContent extends EditRecord
{
    protected static string $resource = ContentEntryResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->getRecord()->draft['title'] ?? 'Edit draft';
    }

    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()->label('Save draft');
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Draft saved';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('preview')
                ->label('Preview draft')
                ->color('gray')
                ->visible(fn (): bool => filled($this->getRecord()->draft))
                ->url(fn (): string => route('showcase.preview', $this->getRecord()), shouldOpenInNewTab: true),
            Action::make('publish')
                ->label(fn (): string => $this->getRecord()->first_published_at ? 'Publish revision' : 'Publish')
                ->visible(fn (): bool => filled($this->getRecord()->draft) && $this->getRecord()->draft != $this->getRecord()->publishedRevision?->payload)
                ->requiresConfirmation()
                ->modalDescription('This makes the last saved draft visible to visitors. Save any unsaved edits first.')
                ->action(function (ContentPublisher $publisher): void {
                    try {
                        $publisher->publish($this->getRecord());
                    } catch (ValidationException $exception) {
                        $this->notifyValidationFailure('Could not publish the draft', $exception);

                        return;
                    }

                    $this->getRecord()->refresh();
                    Notification::make()->success()->title('Published')->send();
                }),
            Action::make('pin')
                ->label('Pin on homepage')
                ->color('gray')
                ->visible(fn (): bool => $this->getRecord()->kind === 'note'
                    && ($this->getRecord()->publishedRevision?->payload['category'] ?? null) === 'agentic-development'
                    && ! $this->isPinned())
                ->action(function (ContentPublisher $publisher): void {
                    try {
                        $publisher->pin($this->getRecord());
                    } catch (ValidationException $exception) {
                        $this->notifyValidationFailure('Could not pin the note', $exception);

                        return;
                    }

                    Notification::make()->success()->title('Pinned on the homepage')->send();
                }),
            Action::make('unpin')
                ->label('Unpin from homepage')
                ->color('gray')
                ->visible(fn (): bool => $this->getRecord()->kind === 'note' && $this->isPinned())
                ->action(function (ContentPublisher $publisher): void {
                    $publisher->unpin($this->getRecord());
                    Notification::make()->success()->title('Unpinned from the homepage')->send();
                }),
            Action::make('unpublish')
                ->color('danger')
                ->visible(fn (): bool => $this->getRecord()->published_revision_id !== null)
                ->requiresConfirmation()
                ->modalDescription('This removes the live entry from the showcase. You can publish it again from its draft.')
                ->action(function (ContentPublisher $publisher): void {
                    $publisher->unpublish($this->getRecord());
                    $this->getRecord()->refresh();
                    Notification::make()->success()->title('Unpublished')->send();
                }),
        ];
    }

    private function isPinned(): bool
    {
        return app(ContentPublisher::class)->pinnedNoteId() === $this->getRecord()->getKey();
    }

    private function notifyValidationFailure(string $title, ValidationException $exception): void
    {
        Notification::make()->danger()->title($title)->body($exception->getMessage())->send();
    }
}
