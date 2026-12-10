<?php

namespace App\Actions\Organizations;

use App\Models\Organization;
use App\Models\Plan;
use App\Support\OrganizationEntitlements;
use Illuminate\Validation\ValidationException;

class StartPlanCheckout
{
    /**
     * Open a Stripe Checkout page for the organization to subscribe to a
     * plan, and get its address.
     *
     * Nothing changes here until Stripe says the payment went through: the
     * webhook it sends then is what records the subscription.
     *
     * @param  'monthly'|'yearly'  $interval
     *
     * @throws ValidationException when the plan is not sold for that interval.
     */
    public function handle(Organization $organization, Plan $plan, string $interval, string $returnUrl): string
    {
        $price = $plan->stripePriceFor($interval);

        if ($price === null) {
            throw ValidationException::withMessages(['interval' => __('This plan cannot be paid for that way.')]);
        }

        return $organization->newSubscription(OrganizationEntitlements::SUBSCRIPTION, $price)
            ->allowPromotionCodes()
            ->checkout([
                'success_url' => $returnUrl.'?checkout=success',
                'cancel_url' => $returnUrl.'?checkout=cancelled',
                'billing_address_collection' => 'required',
                'tax_id_collection' => ['enabled' => true],
                'customer_update' => ['address' => 'auto', 'name' => 'auto'],
            ])
            ->asStripeCheckoutSession()
            ->url;
    }
}
