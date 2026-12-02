<?php

namespace App\Filament\Resources\Content;

use App\Filament\Resources\Content\Pages\CreateContent;
use App\Filament\Resources\Content\Pages\EditContent;
use App\Filament\Resources\Content\Pages\ListContent;
use App\Filament\Resources\Content\RelationManagers\VersionHistory;
use App\Models\ContentEntry;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;

class ContentEntryResource extends Resource
{
    protected static ?string $model = ContentEntry::class;

    protected static ?string $slug = 'content';

    protected static ?string $modelLabel = 'entry';

    protected static ?string $pluralModelLabel = 'showcase content';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Select::make('kind')
                ->label('Content type')
                ->options(fn (string $operation): array => $operation === 'create'
                    ? Arr::only(ContentEntry::KINDS, ['work', 'note', 'award'])
                    : ContentEntry::KINDS)
                ->default('work')
                ->required()
                ->disabledOn('edit')
                ->live(),
            TextInput::make('draft.title')
                ->label(fn (Get $get): string => $get('kind') === 'profile' ? 'Name' : 'Title')
                ->required()
                ->maxLength(160),
            TextInput::make('draft.role')
                ->label('Role')
                ->visible(fn (Get $get): bool => in_array($get('kind'), ['work', 'profile'], true))
                ->maxLength(160),
            Select::make('draft.category')
                ->label('Category')
                ->options(ContentEntry::NOTE_CATEGORIES)
                ->visible(fn (Get $get): bool => $get('kind') === 'note')
                ->required(),
            Textarea::make('draft.summary')
                ->label(fn (Get $get): string => match ($get('kind')) {
                    'profile' => 'Current focus',
                    'availability' => 'Availability message',
                    default => 'Short preview',
                })
                ->rows(2)
                ->maxLength(500),
            MarkdownEditor::make('draft.body')
                ->label(fn (Get $get): string => match ($get('kind')) {
                    'profile' => 'Introduction',
                    'resume' => 'Résumé',
                    default => 'Full text',
                })
                ->disableToolbarButtons(['attachFiles'])
                ->visible(fn (Get $get): bool => $get('kind') !== 'availability')
                ->maxLength(50_000),
            TextInput::make('draft.url')
                ->label('Public link')
                ->rule('url:http,https')
                ->visible(fn (Get $get): bool => in_array($get('kind'), ['work', 'award'], true))
                ->maxLength(2048),
            TextInput::make('draft.contact_url')
                ->label('Additional contact link')
                ->rule('url:http,https')
                ->visible(fn (Get $get): bool => $get('kind') === 'profile')
                ->maxLength(2048),
            TextInput::make('draft.sort_order')
                ->label('Display order')
                ->integer()
                ->minValue(0)
                ->maxValue(10_000)
                ->visible(fn (Get $get): bool => in_array($get('kind'), ['work', 'award'], true)),
            self::attachment('draft.image_path', 'showcase/screenshots')
                ->label('Project screenshot')
                ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                ->visible(fn (Get $get): bool => $get('kind') === 'work'),
            TextInput::make('draft.image_alt')
                ->label('Screenshot description')
                ->maxLength(240)
                ->visible(fn (Get $get): bool => $get('kind') === 'work'),
            self::attachment('draft.pdf_path', 'showcase/resumes')
                ->label('Downloadable résumé PDF')
                ->acceptedFileTypes(['application/pdf'])
                ->visible(fn (Get $get): bool => $get('kind') === 'resume'),
        ]);
    }

    private static function attachment(string $field, string $directory): FileUpload
    {
        $asset = $field === 'draft.pdf_path' ? 'pdf' : 'image';
        $label = $asset === 'pdf' ? 'Résumé PDF' : 'Project screenshot';

        return FileUpload::make($field)
            ->disk('local')
            ->directory($directory)
            ->visibility('private')
            ->maxSize(5120)
            ->previewable(false)
            ->preventFilePathTampering()
            ->getUploadedFileUsing(function (string $file, ?ContentEntry $record) use ($asset, $label): ?array {
                $disk = Storage::disk('local');

                if ($record === null || ! $disk->exists($file)) {
                    return null;
                }

                return [
                    'name' => $label,
                    'size' => $disk->size($file),
                    'type' => $disk->mimeType($file),
                    'url' => route('showcase.preview.asset', ['entry' => $record, 'asset' => $asset]),
                ];
            });
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('publishedRevision');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('updated_at', 'desc')
            ->columns([
                TextColumn::make('draft_title')
                    ->label('Title')
                    ->state(fn (ContentEntry $record): string => $record->draft['title'] ?? ContentEntry::KINDS[$record->kind])
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('draft->title', 'like', "%{$search}%")),
                TextColumn::make('kind')
                    ->label('Type')
                    ->formatStateUsing(fn (string $state): string => ContentEntry::KINDS[$state])
                    ->badge(),
                TextColumn::make('publication')
                    ->state(fn (ContentEntry $record): string => match (true) {
                        $record->published_revision_id !== null && $record->draft != $record->publishedRevision?->payload => 'Published with draft changes',
                        $record->published_revision_id !== null => 'Published',
                        $record->first_published_at !== null => 'Unpublished',
                        default => 'Draft',
                    })
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'Published' => 'success',
                        'Published with draft changes' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('updated_at')->label('Last edited')->dateTime()->sortable(),
            ])
            ->filters([
                SelectFilter::make('kind')->label('Content type')->options(ContentEntry::KINDS),
            ])
            ->recordActions([EditAction::make()]);
    }

    public static function getRelations(): array
    {
        return [VersionHistory::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListContent::route('/'),
            'create' => CreateContent::route('/create'),
            'edit' => EditContent::route('/{record}/edit'),
        ];
    }
}
