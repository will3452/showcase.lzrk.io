<?php

namespace App\Filament\Resources\Content\RelationManagers;

use App\Filament\Resources\Content\ContentEntryResource;
use App\Models\ContentRevision;
use App\Services\ContentPublisher;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class VersionHistory extends RelationManager
{
    protected static string $relationship = 'revisions';

    protected static ?string $title = 'Version history';

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('No published versions yet')
            ->columns([
                TextColumn::make('version_title')
                    ->label('Title')
                    ->state(fn (ContentRevision $record): string => $record->payload['title'] ?? 'Untitled'),
                TextColumn::make('published_at')->label('Published')->dateTime()->sortable(),
                TextColumn::make('version_status')
                    ->label('Status')
                    ->state(fn (ContentRevision $record): string => $this->getOwnerRecord()->published_revision_id === $record->getKey() ? 'Live' : 'Previous')
                    ->badge()
                    ->color(fn (string $state): string => $state === 'Live' ? 'success' : 'gray'),
            ])
            ->recordActions([
                Action::make('restore')
                    ->label('Restore as draft')
                    ->requiresConfirmation()
                    ->modalDescription('This replaces your working draft with a copy of this version. The public page keeps its current version until you publish.')
                    ->action(function (ContentRevision $record, ContentPublisher $publisher): void {
                        $entry = $this->getOwnerRecord();

                        $publisher->restoreAsDraft($entry, $record);
                        Notification::make()->success()->title('Version restored as draft')->send();

                        $this->redirect(ContentEntryResource::getUrl('edit', ['record' => $entry]));
                    }),
            ]);
    }
}
