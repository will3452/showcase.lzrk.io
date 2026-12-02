<?php

namespace App\Filament\Resources\Tickets;

use App\Filament\Resources\Tickets\Pages\CreateTicket;
use App\Filament\Resources\Tickets\Pages\ListTickets;
use App\Filament\Resources\Tickets\Pages\ViewTicket;
use App\Filament\Resources\Tickets\RelationManagers\AttemptHistory;
use App\Models\Ticket;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class TicketResource extends Resource
{
    protected static ?string $model = Ticket::class;

    protected static ?string $slug = 'tickets';

    protected static ?string $recordTitleAttribute = 'title';

    public const PROMPT_MAX_LENGTH = 50_000;

    public const TYPES = [
        Ticket::TYPE_PLAN => 'PLAN',
        Ticket::TYPE_BUILD => 'BUILD',
    ];

    public const STATUSES = [
        Ticket::STATUS_OPEN => 'Open',
        Ticket::STATUS_IN_PROGRESS => 'In progress',
        Ticket::STATUS_FOR_REVIEW => 'For review',
        Ticket::STATUS_BLOCKED => 'Blocked',
        Ticket::STATUS_CLOSED => 'Closed',
    ];

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Select::make('type')->options(self::TYPES)->default(Ticket::TYPE_PLAN)->required()->live(),
            TextInput::make('title')->required()->maxLength(160),
            Textarea::make('prompt')
                ->label('Instructions')
                ->required()
                ->rows(14)
                ->maxLength(self::PROMPT_MAX_LENGTH),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Ticket')->columns(2)->schema([
                TextEntry::make('type')->formatStateUsing(fn (string $state): string => self::TYPES[$state])->badge(),
                TextEntry::make('status')->formatStateUsing(fn (string $state): string => self::STATUSES[$state])
                    ->badge()->color(fn (string $state): string => self::statusColor($state)),
                TextEntry::make('sourcePlan.title')->label('Approved PLAN')
                    ->visible(fn (Ticket $record): bool => $record->sourcePlan !== null)
                    ->url(fn (Ticket $record): string => self::getUrl('view', ['record' => $record->sourcePlan])),
                TextEntry::make('linkedBuild.title')->label('Linked BUILD')
                    ->visible(fn (Ticket $record): bool => $record->linkedBuild !== null)
                    ->url(fn (Ticket $record): string => self::getUrl('view', ['record' => $record->linkedBuild])),
                TextEntry::make('prompt')->label('Instructions')->columnSpanFull()->copyable()
                    ->extraAttributes(['style' => 'white-space: pre-wrap; overflow-wrap: anywhere']),
            ]),
            Section::make('Latest attempt')
                ->visible(fn (Ticket $record): bool => $record->latestAttempt !== null)
                ->columns(2)
                ->schema([
                    TextEntry::make('latestAttempt.agent.name')->label('Agent'),
                    TextEntry::make('latestAttempt.status')->label('Attempt status')->formatStateUsing(fn (string $state): string => ucfirst($state))->badge(),
                    TextEntry::make('latestAttempt.created_at')->label('Claimed')->dateTime(),
                    TextEntry::make('latestAttempt.expires_at')->label('Claim expires')->dateTime(),
                    ViewEntry::make('attempt_result')->columnSpanFull()
                        ->visible(fn (Ticket $record): bool => filled($record->latestAttempt?->result))
                        ->view('filament.tickets.attempt-result')
                        ->viewData(fn (Ticket $record): array => ['result' => $record->latestAttempt?->result ?? []]),
                ]),
        ]);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('latestAttempt.agent');
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('created_at', 'desc')->columns([
            TextColumn::make('title')->searchable()->wrap(),
            TextColumn::make('type')->formatStateUsing(fn (string $state): string => self::TYPES[$state])->badge(),
            TextColumn::make('status')->formatStateUsing(fn (string $state): string => self::STATUSES[$state])
                ->badge()->color(fn (string $state): string => self::statusColor($state)),
            TextColumn::make('latestAttempt.agent.name')->label('Last agent')->placeholder('—'),
            TextColumn::make('created_at')->label('Filed')->dateTime()->sortable(),
        ])->filters([
            SelectFilter::make('type')->options(self::TYPES),
            SelectFilter::make('status')->options(self::STATUSES),
        ])->recordActions([ViewAction::make()]);
    }

    public static function getRelations(): array
    {
        return [AttemptHistory::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTickets::route('/'),
            'create' => CreateTicket::route('/create'),
            'view' => ViewTicket::route('/{record}'),
        ];
    }

    private static function statusColor(string $status): string
    {
        return match ($status) {
            Ticket::STATUS_IN_PROGRESS => 'info',
            Ticket::STATUS_FOR_REVIEW => 'warning',
            Ticket::STATUS_BLOCKED => 'danger',
            Ticket::STATUS_CLOSED => 'success',
            default => 'gray',
        };
    }
}
