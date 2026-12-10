<?php

namespace App\Filament\Resources\Organizations\RelationManagers;

use App\Enums\OrganizationDocumentType;
use App\Models\Organization;
use App\Models\OrganizationDocumentRequest;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * What the reviewer asked a distributor for, and whether it came.
 */
class DocumentRequestsRelationManager extends RelationManager
{
    protected static string $relationship = 'documentRequests';

    protected static ?string $title = 'Document requests';

    /**
     * Only a distributor is ever asked.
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
                TextColumn::make('created_at')
                    ->label('Asked')
                    ->dateTime(),
                TextColumn::make('requested_types')
                    ->label('Documents')
                    ->state(fn (OrganizationDocumentRequest $record): string => ($record->requested_types ?? collect())
                        ->map(fn (OrganizationDocumentType $type): string => $type->label())
                        ->implode(', '))
                    ->placeholder('—'),
                TextColumn::make('message')
                    ->wrap()
                    ->limit(200),
                TextColumn::make('fulfilled_at')
                    ->label('Answered')
                    ->dateTime()
                    ->placeholder('Waiting'),
            ]);
    }
}
