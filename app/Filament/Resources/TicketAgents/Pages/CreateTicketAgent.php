<?php

namespace App\Filament\Resources\TicketAgents\Pages;

use App\Filament\Resources\TicketAgents\TicketAgentResource;
use Filament\Resources\Pages\CreateRecord;

class CreateTicketAgent extends CreateRecord
{
    protected static string $resource = TicketAgentResource::class;

    protected static bool $canCreateAnother = false;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return TicketAgentResource::agentAttributes($data);
    }
}
