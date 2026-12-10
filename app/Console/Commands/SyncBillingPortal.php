<?php

namespace App\Console\Commands;

use App\Models\Plan;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Laravel\Cashier\Cashier;
use Stripe\Product;

/**
 * Point Stripe's billing portal at the plans in the admin panel.
 *
 * The Stripe account is shared with other 3ag products, so the portal gets a
 * configuration of its own instead of the account default. Run it again
 * whenever a plan's prices change.
 */
#[Signature('billing:sync-portal')]
#[Description('Create or update the Stripe billing portal configuration for the offered plans')]
class SyncBillingPortal extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $products = $this->productsWithPrices();

        if ($products === []) {
            $this->components->error('No offered plan has a Stripe price yet. Add the prices in the admin panel first.');

            return self::FAILURE;
        }

        $settings = [
            'business_profile' => ['headline' => config('app.name')],
            'features' => [
                'customer_update' => ['enabled' => true, 'allowed_updates' => ['email', 'address', 'tax_id']],
                'invoice_history' => ['enabled' => true],
                'payment_method_update' => ['enabled' => true],
                'subscription_cancel' => ['enabled' => true, 'mode' => 'at_period_end'],
                'subscription_update' => [
                    'enabled' => true,
                    'default_allowed_updates' => ['price'],
                    'proration_behavior' => 'create_prorations',
                    'products' => $products,
                ],
            ],
            'metadata' => ['app' => config('app.name')],
        ];

        $configurations = Cashier::stripe()->billingPortal->configurations;
        $existing = config('billing.portal_configuration');

        if (is_string($existing) && $existing !== '') {
            $configurations->update($existing, $settings);
            $this->components->info("Updated billing portal configuration {$existing}.");

            return self::SUCCESS;
        }

        $configuration = $configurations->create($settings);

        $this->components->info("Created billing portal configuration {$configuration->id}.");
        $this->line("Set STRIPE_PORTAL_CONFIGURATION={$configuration->id} in the environment so the billing page uses it.");

        return self::SUCCESS;
    }

    /**
     * Group the offered plans' Stripe prices by the Stripe product they belong to.
     *
     * @return list<array{product: string, prices: list<string>}>
     */
    private function productsWithPrices(): array
    {
        $prices = Plan::query()
            ->offered()
            ->get()
            ->flatMap(fn (Plan $plan): array => [$plan->stripe_monthly_price_id, $plan->stripe_yearly_price_id])
            ->filter()
            ->unique()
            ->values();

        $products = [];

        foreach ($prices as $priceId) {
            $price = Cashier::stripe()->prices->retrieve($priceId);
            $product = $price->product instanceof Product ? $price->product->id : (string) $price->product;

            $products[$product][] = $priceId;
        }

        return array_map(
            fn (string $product, array $prices): array => ['product' => $product, 'prices' => $prices],
            array_keys($products),
            $products,
        );
    }
}
