<?php

namespace App\Filament\Resources\Tickets\Pages;

use App\Filament\Resources\Tickets\TicketResource;
use App\Models\Ticket;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class CreateTicket extends CreateRecord
{
    protected static string $resource = TicketResource::class;

    protected static bool $canCreateAnother = false;

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label('Queue ticket');
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Ticket queued';
    }

    protected function handleRecordCreation(array $data): Model
    {
        return Ticket::query()->create([
            'title' => $data['title'],
            'type' => $data['type'],
            'prompt' => $data['prompt'],
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('importPrompt')
                ->label('Import BUILD prompt')
                ->authorize(fn (): bool => TicketResource::canCreate())
                ->visible(fn (): bool => ($this->data['type'] ?? null) === Ticket::TYPE_BUILD)
                ->modalDescription('Import a Markdown or plain text file into Instructions. You can review and edit it before queueing the ticket.')
                ->modalSubmitActionLabel('Import prompt')
                ->schema([
                    FileUpload::make('file')
                        ->label('Prompt file')
                        ->helperText('Use a .md or .txt file up to 200 KB.')
                        ->required()
                        ->nestedRecursiveRule('extensions:md,txt')
                        ->maxSize(200)
                        ->previewable(false)
                        ->preventFilePathTampering()
                        ->storeFiles(false),
                ])
                ->action(function (array $data): void {
                    TicketResource::authorizeCreate();
                    abort_unless(($this->data['type'] ?? null) === Ticket::TYPE_BUILD, 403);
                    $file = $data['file'];
                    $text = $file instanceof TemporaryUploadedFile ? $file->get() : null;

                    if (! is_string($text) || ! mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0")
                        || trim($text) === '' || mb_strlen($text) > TicketResource::PROMPT_MAX_LENGTH) {
                        throw ValidationException::withMessages([
                            $this->getMountedActionSchema()->getStatePath().'.file' => 'Upload a nonempty UTF-8 text file with at most 50,000 characters.',
                        ]);
                    }

                    $this->data['prompt'] = $text;
                    $file->delete();
                }),
        ];
    }
}
