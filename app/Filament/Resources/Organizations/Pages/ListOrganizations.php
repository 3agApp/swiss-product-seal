<?php

namespace App\Filament\Resources\Organizations\Pages;

use App\Enums\OrganizationStatus;
use App\Filament\Resources\Organizations\OrganizationResource;
use App\Models\Organization;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListOrganizations extends ListRecords
{
    protected static string $resource = OrganizationResource::class;

    /**
     * The applications waiting on the admin come first, so the queue is the
     * first thing seen.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            'all' => Tab::make('All'),
            'review' => Tab::make('Awaiting review')
                ->badge(fn (): int => Organization::where('status', OrganizationStatus::Submitted)->count())
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', OrganizationStatus::Submitted)),
            'documents' => Tab::make('Documents requested')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', OrganizationStatus::DocumentsRequested)),
            'drafts' => Tab::make('Not sent yet')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', OrganizationStatus::Draft)),
        ];
    }
}
