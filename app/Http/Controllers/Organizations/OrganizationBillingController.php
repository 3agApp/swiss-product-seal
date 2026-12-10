<?php

namespace App\Http\Controllers\Organizations;

use App\Actions\Organizations\StartPlanCheckout;
use App\Enums\PlanLimit;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\Plan;
use App\Support\OrganizationEntitlements;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Cashier\Subscription;
use Stripe\Exception\ApiErrorException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The plan an approved distributor pays for.
 *
 * Choosing one goes through Stripe Checkout. Changing, cancelling and
 * invoices go through Stripe's billing portal, so the only state kept here
 * is what Stripe's webhooks report back.
 */
class OrganizationBillingController extends Controller
{
    /**
     * Show the plans, what the organization uses, and what it pays for.
     */
    public function show(Request $request, Organization $organization): Response
    {
        Gate::authorize('viewBilling', $organization);

        $entitlements = $organization->entitlements();
        $subscription = $entitlements->subscription();
        $currentPlan = $entitlements->plan();

        return Inertia::render('organizations/billing', [
            'organization' => [
                'id' => $organization->id,
                'name' => $organization->name,
                'slug' => $organization->slug,
            ],
            'standing' => match (true) {
                $organization->billing_exempt => 'exempt',
                $subscription !== null => 'subscribed',
                $entitlements->inGracePeriod() => 'grace',
                default => 'read_only',
            },
            'graceEndsAt' => $organization->billing_grace_ends_at?->toISOString(),
            'subscription' => $subscription === null ? null : [
                'status' => $subscription->stripe_status,
                'interval' => match ($subscription->stripe_price) {
                    null => null,
                    $currentPlan?->stripe_yearly_price_id => 'yearly',
                    default => 'monthly',
                },
                'endsAt' => $subscription->ends_at?->toISOString(),
                'onTrial' => $subscription->onTrial(),
                'trialEndsAt' => $subscription->trial_ends_at?->toISOString(),
            ],
            'currentPlanName' => $currentPlan?->name,
            'usage' => $entitlements->usage(),
            'plans' => Plan::query()->offered()->get()->map(fn (Plan $plan) => [
                'id' => $plan->id,
                'name' => $plan->name,
                'description' => $plan->description,
                'monthlyPrice' => $plan->monthly_price,
                'yearlyPrice' => $plan->yearly_price,
                'hasMonthly' => $plan->stripe_monthly_price_id !== null,
                'hasYearly' => $plan->stripe_yearly_price_id !== null,
                'limits' => array_map(fn (PlanLimit $limit) => [
                    'key' => $limit->value,
                    'label' => $limit->label(),
                    'max' => $plan->limitFor($limit),
                ], PlanLimit::cases()),
                'isCurrent' => $plan->is($currentPlan),
            ]),
            'currency' => strtoupper((string) config('cashier.currency')),
            'canManage' => $request->user()->can('manageBilling', $organization),
            'hasBillingAccount' => $organization->hasStripeId(),
        ]);
    }

    /**
     * Send the owner to Stripe to pay for a plan.
     */
    public function checkout(Request $request, Organization $organization, StartPlanCheckout $checkout): HttpResponse
    {
        Gate::authorize('manageBilling', $organization);

        $validated = $request->validate([
            'plan' => ['required', 'integer', Rule::exists(Plan::class, 'id')->where('is_active', true)],
            'interval' => ['required', Rule::in(['monthly', 'yearly'])],
        ]);

        /**
         * Any subscription not yet ended counts, an unpaid one included:
         * it is settled or cancelled through Manage billing, not by
         * starting another beside it.
         */
        $hasSubscription = Subscription::query()
            ->where($organization->getForeignKey(), $organization->id)
            ->where('type', OrganizationEntitlements::SUBSCRIPTION)
            ->get()
            ->contains(fn (Subscription $subscription): bool => ! $subscription->ended());

        if ($hasSubscription) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => __('Your organization already has a plan. Change it under Manage billing.'),
            ]);

            return back();
        }

        try {
            $url = $checkout->handle(
                $organization,
                Plan::query()->whereKey($validated['plan'])->firstOrFail(),
                $validated['interval'],
                route('organizations.billing.show', $organization),
            );
        } catch (ApiErrorException $exception) {
            report($exception);

            Inertia::flash('toast', [
                'type' => 'error',
                'message' => __('The payment page could not be opened. Please try again in a moment.'),
            ]);

            return back();
        }

        return Inertia::location($url);
    }

    /**
     * Send the owner to Stripe's billing portal, to change or cancel the
     * plan, update the card, or fetch invoices.
     */
    public function portal(Organization $organization): RedirectResponse
    {
        Gate::authorize('manageBilling', $organization);

        abort_unless($organization->hasStripeId(), 404);

        return $organization->redirectToBillingPortal(
            route('organizations.billing.show', $organization),
            array_filter(['configuration' => config('billing.portal_configuration')]),
        );
    }
}
