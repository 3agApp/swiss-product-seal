<?php

use App\Filament\Resources\Organizations\Pages\EditOrganization;
use App\Filament\Resources\Plans\Pages\CreatePlan;
use App\Filament\Resources\Plans\Pages\EditPlan;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    config(['admin.email' => 'admin@example.com']);

    $this->actingAs(User::factory()->create(['email' => 'admin@example.com']));
});

test('the admin sets up a plan with prices in francs and its limits', function () {
    Livewire::test(CreatePlan::class)
        ->fillForm([
            'name' => 'Starter',
            'slug' => 'starter',
            'stripe_monthly_price_id' => 'price_monthly123',
            'monthly_price' => '49.90',
            'stripe_yearly_price_id' => 'price_yearly123',
            'yearly_price' => '499',
            'max_products' => 50,
            'max_members' => null,
            'is_active' => true,
            'sort_order' => 1,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Plan::query()->sole())
        ->monthly_price->toBe(4990)
        ->yearly_price->toBe(49900)
        ->max_products->toBe(50)
        ->max_members->toBeNull();
});

test('a plan needs a Stripe price to be sold at', function () {
    Livewire::test(CreatePlan::class)
        ->fillForm(['name' => 'Starter', 'slug' => 'starter', 'sort_order' => 0])
        ->call('create')
        ->assertHasFormErrors(['stripe_monthly_price_id' => 'required_without', 'stripe_yearly_price_id' => 'required_without']);
});

test('editing a plan shows its prices in francs', function () {
    $plan = Plan::factory()->create(['monthly_price' => 4990]);

    Livewire::test(EditPlan::class, ['record' => $plan->getRouteKey()])
        ->assertSchemaStateSet(['monthly_price' => '49.90']);
});

test('the admin can exempt a distributor from billing or extend its grace period', function () {
    $organization = Organization::factory()->billable()->create();

    Livewire::test(EditOrganization::class, ['record' => $organization->getRouteKey()])
        ->fillForm([
            'billing_exempt' => true,
            'billing_grace_ends_at' => '2027-01-31 00:00:00',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($organization->fresh())
        ->billing_exempt->toBeTrue()
        ->billing_grace_ends_at->toDateString()->toBe('2027-01-31');
});
