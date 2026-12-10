<?php

use App\Models\Plan;

/**
 * Answer Stripe like an account whose prices belong to the given products.
 *
 * @param  array<string, string>  $productOfPrice
 * @return object{requests: list<array{method: string, path: string, params: array<string, mixed>}>}
 */
function fakeStripePortalAccount(array $productOfPrice): object
{
    return fakeStripe(fn (string $method, string $path): array => match (true) {
        str_starts_with($path, '/v1/prices/') => [
            'id' => $price = basename($path),
            'object' => 'price',
            'product' => $productOfPrice[$price],
        ],
        default => ['id' => 'bpc_new', 'object' => 'billing_portal.configuration'],
    });
}

/**
 * Get the request that created or updated the portal configuration.
 *
 * @param  object{requests: list<array{method: string, path: string, params: array<string, mixed>}>}  $stripe
 * @return array{method: string, path: string, params: array<string, mixed>}
 */
function portalConfigurationRequest(object $stripe): array
{
    return collect($stripe->requests)->firstOrFail(
        fn (array $request): bool => str_starts_with($request['path'], '/v1/billing_portal/configurations'),
    );
}

test('it sets up a billing portal that offers the plans in the admin panel', function () {
    Plan::factory()->create([
        'stripe_monthly_price_id' => 'price_starter_month',
        'stripe_yearly_price_id' => 'price_starter_year',
    ]);
    Plan::factory()->create(['stripe_monthly_price_id' => 'price_pro_month', 'stripe_yearly_price_id' => null]);
    Plan::factory()->create(['stripe_monthly_price_id' => 'price_retired', 'is_active' => false]);

    $stripe = fakeStripePortalAccount([
        'price_starter_month' => 'prod_starter',
        'price_starter_year' => 'prod_starter',
        'price_pro_month' => 'prod_pro',
    ]);

    $this->artisan('billing:sync-portal')
        ->expectsOutputToContain('STRIPE_PORTAL_CONFIGURATION=bpc_new')
        ->assertSuccessful();

    $request = portalConfigurationRequest($stripe);

    expect($request['path'])->toBe('/v1/billing_portal/configurations')
        ->and($request['params']['features']['subscription_update']['products'])->toBe([
            ['product' => 'prod_starter', 'prices' => ['price_starter_month', 'price_starter_year']],
            ['product' => 'prod_pro', 'prices' => ['price_pro_month']],
        ])
        ->and($request['params']['features']['subscription_cancel']['mode'])->toBe('at_period_end');
});

test('it updates the configuration the app already uses instead of making another', function () {
    config(['billing.portal_configuration' => 'bpc_existing']);

    Plan::factory()->create(['stripe_monthly_price_id' => 'price_month', 'stripe_yearly_price_id' => null]);

    $stripe = fakeStripePortalAccount(['price_month' => 'prod_plan']);

    $this->artisan('billing:sync-portal')->assertSuccessful();

    expect(portalConfigurationRequest($stripe)['path'])->toBe('/v1/billing_portal/configurations/bpc_existing');
});

test('it refuses to set up a portal with no plan to offer', function () {
    Plan::factory()->create(['stripe_monthly_price_id' => null, 'stripe_yearly_price_id' => null]);

    $stripe = fakeStripePortalAccount([]);

    $this->artisan('billing:sync-portal')->assertFailed();

    expect($stripe->requests)->toBe([]);
});
