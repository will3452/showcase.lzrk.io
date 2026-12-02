<?php

namespace App\Filament\Resources\Content\Pages;

use App\Filament\Resources\Content\ContentEntryResource;
use App\Models\ContentEntry;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

class CreateContent extends CreateRecord
{
    protected static string $resource = ContentEntryResource::class;

    protected static bool $canCreateAnother = false;

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label('Save draft');
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Draft saved';
    }

    protected function handleRecordCreation(array $data): Model
    {
        $base = Str::limit(Str::slug($data['draft']['title']), 120, '') ?: 'entry';
        $data['slug'] = $base;

        try {
            return ContentEntry::query()->create($data);
        } catch (UniqueConstraintViolationException) {
            $data['slug'] = $base.'-'.Str::lower(Str::random(8));

            return ContentEntry::query()->create($data);
        }
    }
}
