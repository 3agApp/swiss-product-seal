<?php

namespace App\Filament\Resources\Organizations\RelationManagers;

use App\Enums\OrganizationDocumentType;
use App\Models\Organization;
use App\Models\OrganizationDocument;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The papers a distributor filed with its application, for the reviewer to
 * download and read.
 */
class ApplicationDocumentsRelationManager extends RelationManager
{
    protected static string $relationship = 'applicationDocuments';

    protected static ?string $title = 'Application documents';

    /**
     * Only a distributor applies.
     */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Organization && $ownerRecord->isDistributor();
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('type')
                    ->badge()
                    ->formatStateUsing(fn (OrganizationDocumentType $state): string => $state->label()),
                TextColumn::make('name')
                    ->label('File'),
                TextColumn::make('size')
                    ->formatStateUsing(fn (int $state): string => Number::fileSize($state)),
                TextColumn::make('documentRequest.created_at')
                    ->label('In answer to request of')
                    ->dateTime()
                    ->placeholder('—'),
                TextColumn::make('created_at')
                    ->label('Uploaded')
                    ->dateTime(),
            ])
            ->recordActions([
                Action::make('download')
                    ->label('Download')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->action(fn (OrganizationDocument $record): StreamedResponse => Storage::disk(OrganizationDocument::DISK)
                        ->download($record->path, $record->name)),
            ]);
    }
}
