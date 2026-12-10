<?php

namespace App\Filament\Resources\Organizations\Schemas;

use App\Enums\LegalForm;
use App\Enums\OrganizationStatus;
use App\Enums\OrganizationType;
use App\Filament\Resources\Users\UserResource;
use App\Models\Organization;
use App\Support\OrganizationEntitlements;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class OrganizationInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Organization')
                    ->columns(3)
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('name'),
                        TextEntry::make('slug'),
                        TextEntry::make('type')
                            ->badge()
                            ->formatStateUsing(fn (OrganizationType $state): string => $state->label()),
                        TextEntry::make('ownerMembership.user.email')
                            ->label('Owner')
                            ->placeholder('No owner')
                            ->url(fn (Organization $record): ?string => $record->ownerMembership
                                ? UserResource::getUrl('view', ['record' => $record->ownerMembership->user_id])
                                : null),
                        TextEntry::make('memberships_count')
                            ->label('Members')
                            ->state(fn (Organization $record): int => $record->memberships()->count()),
                        TextEntry::make('products_count')
                            ->label('Products')
                            ->state(fn (Organization $record): int => $record->products()->count()),
                        TextEntry::make('connections_count')
                            ->label(fn (Organization $record): string => $record->isDistributor() ? 'Suppliers' : 'Distributors')
                            ->state(fn (Organization $record): int => $record->isDistributor()
                                ? $record->supplierConnections()->count()
                                : $record->distributorConnections()->count()),
                        TextEntry::make('created_at')
                            ->label('Created')
                            ->dateTime(),
                    ]),
                Section::make('Billing')
                    ->columns(3)
                    ->columnSpanFull()
                    ->visible(fn (Organization $record): bool => $record->isDistributor() && $record->isActive())
                    ->schema([
                        TextEntry::make('billing_standing')
                            ->label('Standing')
                            ->badge()
                            ->state(fn (Organization $record): string => match (true) {
                                $record->billing_exempt => 'Exempt',
                                $record->entitlements()->subscription() !== null => 'Subscribed',
                                $record->entitlements()->inGracePeriod() => 'Grace period',
                                default => 'Read-only',
                            })
                            ->color(fn (string $state): string => match ($state) {
                                'Subscribed', 'Exempt' => 'success',
                                'Grace period' => 'warning',
                                default => 'danger',
                            }),
                        TextEntry::make('billing_plan')
                            ->label('Plan')
                            ->state(fn (Organization $record): ?string => $record->entitlements()->plan()->name
                                ?? $record->entitlements()->subscription()?->stripe_price)
                            ->placeholder('No plan'),
                        TextEntry::make('billing_subscription_status')
                            ->label('Subscription')
                            ->state(fn (Organization $record): ?string => $record->subscription(OrganizationEntitlements::SUBSCRIPTION)?->stripe_status)
                            ->helperText(fn (Organization $record): ?string => ($endsAt = $record->subscription(OrganizationEntitlements::SUBSCRIPTION)?->ends_at)
                                ? 'Cancelled, runs until '.$endsAt->toFormattedDateString()
                                : null)
                            ->placeholder('None'),
                        TextEntry::make('billing_grace_ends_at')
                            ->label('Grace period ends')
                            ->dateTime()
                            ->placeholder('—'),
                        TextEntry::make('stripe_id')
                            ->label('Stripe customer')
                            ->copyable()
                            ->url(fn (Organization $record): ?string => $record->stripe_id
                                ? 'https://dashboard.stripe.com/customers/'.$record->stripe_id
                                : null, shouldOpenInNewTab: true)
                            ->placeholder('—'),
                    ]),
                Section::make('Application')
                    ->columns(3)
                    ->columnSpanFull()
                    ->visible(fn (Organization $record): bool => $record->isDistributor())
                    ->schema([
                        TextEntry::make('status')
                            ->badge()
                            ->color(fn (OrganizationStatus $state): string => $state->color())
                            ->formatStateUsing(fn (OrganizationStatus $state): string => $state->label()),
                        TextEntry::make('submitted_at')
                            ->label('Sent')
                            ->dateTime()
                            ->placeholder('Not sent yet'),
                        TextEntry::make('reviewed_at')
                            ->label('Last reviewed')
                            ->dateTime()
                            ->placeholder('—'),
                        TextEntry::make('legal_name')
                            ->placeholder('—'),
                        TextEntry::make('legal_form')
                            ->formatStateUsing(fn (?LegalForm $state): string => $state?->label() ?? '—')
                            ->placeholder('—'),
                        TextEntry::make('registration_number')
                            ->label('Company number (UID)')
                            ->copyable()
                            ->url(fn (Organization $record): ?string => filled($record->registration_number)
                                ? 'https://www.uid.admin.ch/Search.aspx?uid='.urlencode((string) $record->registration_number)
                                : null, shouldOpenInNewTab: true)
                            ->placeholder('—'),
                        TextEntry::make('vat_number')
                            ->label('VAT number')
                            ->placeholder('—'),
                        TextEntry::make('represented_by')
                            ->label('Authorised signatory')
                            ->placeholder('—'),
                        TextEntry::make('address')
                            ->state(fn (Organization $record): string => collect([
                                $record->street,
                                $record->address_line_2,
                                trim($record->postal_code.' '.$record->city),
                                $record->country?->label(),
                            ])->filter()->implode(', '))
                            ->placeholder('—'),
                        TextEntry::make('email')
                            ->placeholder('—'),
                        TextEntry::make('phone')
                            ->placeholder('—'),
                        TextEntry::make('website')
                            ->url(fn (Organization $record): ?string => $record->website, shouldOpenInNewTab: true)
                            ->placeholder('—'),
                        TextEntry::make('business_description')
                            ->label('What the company sells')
                            ->columnSpanFull()
                            ->placeholder('—'),
                        TextEntry::make('rejection_reason')
                            ->label('Reason for rejection')
                            ->columnSpanFull()
                            ->visible(fn (Organization $record): bool => $record->status === OrganizationStatus::Rejected),
                    ]),
            ]);
    }
}
