<?php

namespace App\Filament\Resources\Tickets\Pages;

use App\Filament\Resources\Tickets\TicketResource;
use App\Services\TicketQueue;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListTickets extends ListRecords
{
    protected static string $resource = TicketResource::class;

    public function mount(): void
    {
        parent::mount();

        app(TicketQueue::class)->expireClaims();
    }

    protected function authorizeAccess(): void
    {
        TicketResource::authorizeViewAny();
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New ticket')];
    }
}
