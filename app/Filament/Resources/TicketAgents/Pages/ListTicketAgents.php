<?php

namespace App\Filament\Resources\TicketAgents\Pages;

use App\Filament\Resources\TicketAgents\TicketAgentResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListTicketAgents extends ListRecords
{
    protected static string $resource = TicketAgentResource::class;

    protected function authorizeAccess(): void
    {
        TicketAgentResource::authorizeViewAny();
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New agent')];
    }
}
