<?php

namespace App\Filament\Resources\Plans\Schemas;

use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

class PlanForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Plan')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255)
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Set $set, ?string $state, string $operation) => $operation === 'create'
                                ? $set('slug', Str::slug((string) $state))
                                : null),
                        TextInput::make('slug')
                            ->required()
                            ->maxLength(255)
                            ->alphaDash()
                            ->unique(ignoreRecord: true),
                        Textarea::make('description')
                            ->helperText('Shown to distributors on the plan card.')
                            ->columnSpanFull(),
                        Toggle::make('is_active')
                            ->label('Offered to distributors')
                            ->helperText('Organizations already on a plan keep it when it is no longer offered.')
                            ->default(true),
                        TextInput::make('sort_order')
                            ->numeric()
                            ->integer()
                            ->default(0)
                            ->required(),
                    ]),
                Section::make('Stripe prices')
                    ->description('Create the prices in Stripe first, then paste their IDs here. The amounts below are only what the plan page shows; Stripe charges what the price says.')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('stripe_monthly_price_id')
                            ->label('Monthly price ID')
                            ->placeholder('price_...')
                            ->startsWith('price_')
                            ->unique(ignoreRecord: true)
                            ->requiredWithout('stripe_yearly_price_id'),
                        TextInput::make('monthly_price')
                            ->label('Monthly amount')
                            ->numeric()
                            ->minValue(0)
                            ->step(0.05)
                            ->prefix('CHF')
                            ->formatStateUsing(fn (?int $state): ?string => $state === null ? null : number_format($state / 100, 2, '.', ''))
                            ->dehydrateStateUsing(fn (mixed $state): ?int => blank($state) ? null : (int) round(((float) $state) * 100))
                            ->requiredWith('stripe_monthly_price_id'),
                        TextInput::make('stripe_yearly_price_id')
                            ->label('Yearly price ID')
                            ->placeholder('price_...')
                            ->startsWith('price_')
                            ->unique(ignoreRecord: true)
                            ->requiredWithout('stripe_monthly_price_id'),
                        TextInput::make('yearly_price')
                            ->label('Yearly amount')
                            ->numeric()
                            ->minValue(0)
                            ->step(0.05)
                            ->prefix('CHF')
                            ->formatStateUsing(fn (?int $state): ?string => $state === null ? null : number_format($state / 100, 2, '.', ''))
                            ->dehydrateStateUsing(fn (mixed $state): ?int => blank($state) ? null : (int) round(((float) $state) * 100))
                            ->requiredWith('stripe_yearly_price_id'),
                    ]),
                Section::make('Limits')
                    ->description('Leave a limit empty for no limit.')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('max_products')
                            ->label('Products')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->placeholder('Unlimited'),
                        TextInput::make('max_members')
                            ->label('Team members')
                            ->helperText('Counts members and open invitations.')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->placeholder('Unlimited'),
                        TextInput::make('max_serial_labels_per_month')
                            ->label('Serialised labels a month')
                            ->helperText('Labels issued in a calendar month, withdrawn ones included.')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->placeholder('Unlimited'),
                    ]),
            ]);
    }
}
