<?php

namespace App\Filament\Resources\Organizations\RelationManagers;

use App\Models\Organization;
use App\Models\OrganizationDeclaration;
use App\Models\OrganizationDocument;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Every declaration a distributor signed, with the PDF of each.
 */
class DeclarationsRelationManager extends RelationManager
{
    protected static string $relationship = 'declarations';

    protected static ?string $title = 'Signed declarations';

    /**
     * Only a distributor signs one.
     */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Organization && $ownerRecord->isDistributor();
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('accepted_at', 'desc')
            ->columns([
                TextColumn::make('signer_name')
                    ->label('Signed by')
                    ->description(fn (OrganizationDeclaration $record): string => $record->signer_role),
                TextColumn::make('user.email')
                    ->label('Account')
                    ->placeholder('Deleted user'),
                TextColumn::make('contract_version')
                    ->label('Version'),
                TextColumn::make('accepted_at')
                    ->label('Signed at')
                    ->dateTime(),
                TextColumn::make('ip_address')
                    ->label('IP address'),
            ])
            ->recordActions([
                Action::make('download')
                    ->label('PDF')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->visible(fn (OrganizationDeclaration $record): bool => $record->pdf_path !== null)
                    ->action(fn (OrganizationDeclaration $record): StreamedResponse => Storage::disk(OrganizationDocument::DISK)
                        ->download((string) $record->pdf_path, "declaration-{$record->id}.pdf")),
            ]);
    }
}
