<?php

namespace App\Filament\Resources\Content\Pages;

use App\Filament\Resources\Content\ContentEntryResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListContent extends ListRecords
{
    protected static string $resource = ContentEntryResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New draft')];
    }
}
