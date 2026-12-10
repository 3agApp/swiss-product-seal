<?php

namespace App\Filament\Resources\Plans\Tables;

use App\Models\Plan;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PlansTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->description(fn (Plan $record): string => $record->slug),
                TextColumn::make('monthly_price')
                    ->label('Monthly')
                    ->money('CHF', divideBy: 100)
                    ->placeholder('—'),
                TextColumn::make('yearly_price')
                    ->label('Yearly')
                    ->money('CHF', divideBy: 100)
                    ->placeholder('—'),
                TextColumn::make('max_products')
                    ->label('Products')
                    ->placeholder('Unlimited'),
                TextColumn::make('max_members')
                    ->label('Team members')
                    ->placeholder('Unlimited'),
                TextColumn::make('max_serial_labels_per_month')
                    ->label('Labels a month')
                    ->placeholder('Unlimited'),
                IconColumn::make('is_active')
                    ->label('Offered')
                    ->boolean(),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }
}
