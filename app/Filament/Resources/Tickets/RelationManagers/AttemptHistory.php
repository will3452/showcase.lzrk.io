<?php

namespace App\Filament\Resources\Tickets\RelationManagers;

use App\Filament\Resources\Tickets\TicketResource;
use App\Models\TicketAttempt;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;

class AttemptHistory extends RelationManager
{
    protected static string $relationship = 'attempts';

    protected static ?string $title = 'Attempt history';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return TicketResource::canView($ownerRecord);
    }

    public function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')->emptyStateHeading('No attempts yet')->columns([
            TextColumn::make('id')->label('Attempt'),
            TextColumn::make('agent.name')->label('Agent'),
            TextColumn::make('status')->formatStateUsing(fn (string $state): string => ucfirst($state))->badge(),
            TextColumn::make('created_at')->label('Claimed')->dateTime(),
            TextColumn::make('expires_at')->label('Claim expires')->dateTime(),
            TextColumn::make('finished_at')->label('Finished')->dateTime(),
        ])->recordActions([
            Action::make('viewResult')
                ->label('View result')
                ->authorize(fn (): bool => TicketResource::canView($this->getOwnerRecord()))
                ->visible(fn (TicketAttempt $record): bool => filled($record->result))
                ->modalHeading(fn (TicketAttempt $record): string => 'Attempt #'.$record->id)
                ->modalContent(fn (TicketAttempt $record): View => view('filament.tickets.attempt-result', ['result' => $record->result ?? []]))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Close'),
        ]);
    }
}
