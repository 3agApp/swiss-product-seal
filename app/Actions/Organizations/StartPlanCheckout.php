<?php

namespace App\Actions\Organizations;

use App\Models\Organization;
use App\Models\Plan;
use App\Support\OrganizationEntitlements;
use Illuminate\Validation\ValidationException;
use Laravel\Cashier\Cashier;
use Stripe\Exception\ApiErrorException;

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
     * @throws ApiErrorException when Stripe refuses or cannot be reached.
     */
    public function handle(Organization $organization, Plan $plan, string $interval, string $returnUrl): string
    {
        $price = $plan->stripePriceFor($interval);

        if ($price === null) {
            throw ValidationException::withMessages(['interval' => __('This plan cannot be paid for that way.')]);
        }

        $organization->createOrGetStripeCustomer();

        $this->expireOpenSessions($organization);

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

    /**
     * Close any Checkout page the organization opened before and did not
     * pay.
     *
     * Each page would start its own subscription, so an owner who went back
     * and chose another plan, or opened two tabs, could otherwise pay for
     * two. Only the newest page can be paid.
     *
     * @throws ApiErrorException
     */
    private function expireOpenSessions(Organization $organization): void
    {
        $sessions = Cashier::stripe()->checkout->sessions;

        $open = $sessions->all([
            'customer' => $organization->stripe_id,
            'status' => 'open',
            'limit' => 100,
        ]);

        foreach ($open->autoPagingIterator() as $session) {
            $sessions->expire($session->id);
        }
    }
}
