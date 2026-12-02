<?php

namespace App\Filament\Resources\TicketAgents;

use App\Filament\Resources\TicketAgents\Pages\CreateTicketAgent;
use App\Filament\Resources\TicketAgents\Pages\EditTicketAgent;
use App\Filament\Resources\TicketAgents\Pages\ListTicketAgents;
use App\Filament\Resources\Tickets\TicketResource;
use App\Models\Ticket;
use App\Models\TicketAgent;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class TicketAgentResource extends Resource
{
    protected static ?string $model = TicketAgent::class;

    protected static ?string $slug = 'agents';

    protected static ?string $modelLabel = 'agent';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('name')->required()->maxLength(120),
            CheckboxList::make('ticket_types')->label('Allowed ticket types')->options(TicketResource::TYPES)->required(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')->columns([
            TextColumn::make('name')->searchable()->sortable(),
            TextColumn::make('ticket_types')->label('Allowed tickets')
                ->state(fn (TicketAgent $record): array => array_map(fn (string $type): string => TicketResource::TYPES[$type], $record->allowedTypes()))
                ->badge(),
            TextColumn::make('credential')->label('Credential')
                ->state(fn (TicketAgent $record): string => match (true) {
                    $record->revoked_at !== null => 'Revoked',
                    $record->token_hash === null => 'Awaiting token',
                    default => 'Active',
                })
                ->color(fn (string $state): string => match ($state) {
                    'Active' => 'success',
                    'Revoked' => 'danger',
                    default => 'gray',
                })
                ->badge(),
            TextColumn::make('last_seen_at')->label('Last seen')->dateTime()->sortable()->placeholder('Never'),
        ])->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTicketAgents::route('/'),
            'create' => CreateTicketAgent::route('/create'),
            'edit' => EditTicketAgent::route('/{record}/edit'),
        ];
    }

    /** @return array{name: string, can_plan: bool, can_build: bool} */
    public static function agentAttributes(array $data): array
    {
        return [
            'name' => $data['name'],
            'can_plan' => in_array(Ticket::TYPE_PLAN, $data['ticket_types'], true),
            'can_build' => in_array(Ticket::TYPE_BUILD, $data['ticket_types'], true),
        ];
    }
}
