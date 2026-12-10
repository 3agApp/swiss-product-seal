<?php

namespace App\Filament\Resources\Organizations;

use App\Actions\Organizations\DeleteOrganization;
use App\Actions\Organizations\ReviewOrganizationApplication;
use App\Enums\OrganizationDocumentType;
use App\Enums\OrganizationStatus;
use App\Models\Organization;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * The actions an admin can take on a organization, shared by its pages.
 */
class OrganizationActions
{
    /**
     * Let a distributor in.
     *
     * Offered once the application has been sent, and again for one that
     * was asked for documents or turned down, in case the admin decides it
     * after all on what is already there.
     */
    public static function approve(): Action
    {
        return Action::make('approve')
            ->label('Approve')
            ->icon(Heroicon::OutlinedCheckBadge)
            ->color('success')
            ->visible(fn (Organization $record): bool => $record->isDistributor() && ! $record->isActive() && $record->status !== OrganizationStatus::Draft)
            ->requiresConfirmation()
            ->modalDescription(fn (Organization $record): string => "{$record->name} can start using the platform, and its managers are emailed.")
            ->action(function (Organization $record): void {
                app(ReviewOrganizationApplication::class)->approve($record);

                Notification::make()->title('Organization approved')->success()->send();
            });
    }

    /**
     * Hand the application back, asking for more.
     */
    public static function requestDocuments(): Action
    {
        return Action::make('requestDocuments')
            ->label('Ask for documents')
            ->icon(Heroicon::OutlinedDocumentPlus)
            ->color('info')
            ->visible(fn (Organization $record): bool => $record->isDistributor() && $record->status === OrganizationStatus::Submitted)
            ->schema([
                CheckboxList::make('types')
                    ->label('Documents to upload')
                    ->options(OrganizationDocumentType::labels()),
                Textarea::make('message')
                    ->label('Message to the applicant')
                    ->helperText('Emailed word for word and shown at the top of their application.')
                    ->rows(5)
                    ->required()
                    ->maxLength(2000),
            ])
            ->action(function (Organization $record, array $data): void {
                app(ReviewOrganizationApplication::class)->requestDocuments(
                    $record,
                    $data['message'],
                    array_values(array_map(fn (string $type) => OrganizationDocumentType::from($type), $data['types'] ?? [])),
                );

                Notification::make()->title('Documents requested')->success()->send();
            });
    }

    /**
     * Turn the application down.
     */
    public static function reject(): Action
    {
        return Action::make('reject')
            ->label('Reject')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (Organization $record): bool => $record->isDistributor() && in_array($record->status, [OrganizationStatus::Submitted, OrganizationStatus::DocumentsRequested], true))
            ->schema([
                Textarea::make('reason')
                    ->label('Reason')
                    ->helperText('Emailed to the applicant.')
                    ->rows(4)
                    ->required()
                    ->maxLength(2000),
            ])
            ->action(function (Organization $record, array $data): void {
                app(ReviewOrganizationApplication::class)->reject($record, $data['reason']);

                Notification::make()->title('Application rejected')->success()->send();
            });
    }

    public static function delete(): DeleteAction
    {
        return DeleteAction::make()
            ->modalDescription('This cannot be undone. The organization goes, and with it its members, pending invitations, categories, templates, supplier connections, brands, products and every document filed against them.')
            ->using(function (Organization $record): bool {
                app(DeleteOrganization::class)->handle($record);

                return true;
            });
    }
}
