<?php

namespace App\Support;

use App\Enums\PlanLimit;
use App\Models\Organization;
use App\Models\Plan;
use Illuminate\Auth\Access\Response;
use Laravel\Cashier\Subscription;

/**
 * What an organization's plan lets it do, worked out in one place so the
 * policies, the import and the pages all agree.
 *
 * Only a distributor pays. A supplier is invited and vouched for by one, so
 * it is never limited. A distributor the admin has exempted, or one still in
 * the grace period it was given when plans arrived, is not limited either.
 * Otherwise the plan it subscribes to sets the ceilings, and a distributor
 * without one is read-only: it keeps everything it has, but cannot add to it.
 */
class OrganizationEntitlements
{
    /**
     * The name Cashier knows the organization's subscription by.
     */
    public const string SUBSCRIPTION = 'default';

    public function __construct(private readonly Organization $organization)
    {
        //
    }

    /**
     * Get the subscription the organization pays for, while it is valid.
     *
     * Valid includes a subscription cancelled but not yet run out, and a
     * trial; not one whose payment is incomplete or overdue.
     */
    public function subscription(): ?Subscription
    {
        $subscription = $this->organization->subscription(self::SUBSCRIPTION);

        return $subscription?->valid() ? $subscription : null;
    }

    /**
     * Get the plan the organization subscribes to, if it is one on offer.
     */
    public function plan(): ?Plan
    {
        return Plan::forStripePrice($this->subscription()?->stripe_price);
    }

    /**
     * Determine if the organization is in the grace period it was given to
     * choose a plan.
     */
    public function inGracePeriod(): bool
    {
        return $this->organization->billing_grace_ends_at?->isFuture() ?? false;
    }

    /**
     * Determine if no plan applies to the organization at all.
     *
     * A distributor still applying cannot buy a plan yet, so it is not held
     * to one: its people can invite a colleague to help with the papers.
     * Everything else it might add is closed to it until approval anyway.
     *
     * The grace period only stands in for a plan: once one is bought, its
     * limits apply straight away.
     */
    public function isUnrestricted(): bool
    {
        return ! $this->organization->isDistributor()
            || ! $this->organization->isActive()
            || $this->organization->billing_exempt
            || ($this->inGracePeriod() && $this->subscription() === null);
    }

    /**
     * Determine if the organization needs a plan before it may add anything.
     */
    public function isReadOnly(): bool
    {
        return $this->organization->isDistributor()
            && $this->organization->isActive()
            && ! $this->isUnrestricted()
            && $this->subscription() === null;
    }

    /**
     * Get the most the organization may have of a thing, or null for no
     * limit.
     *
     * A subscription to a price no plan claims any more -- a plan the admin
     * removed -- is still being paid for, so it is not held against the
     * organization.
     */
    public function limitFor(PlanLimit $limit): ?int
    {
        if ($this->isUnrestricted()) {
            return null;
        }

        if ($this->subscription() === null) {
            return 0;
        }

        return $this->plan()?->limitFor($limit);
    }

    /**
     * Determine if the organization may add this many more of a thing.
     */
    public function allows(PlanLimit $limit, int $adding = 1): bool
    {
        $max = $this->limitFor($limit);

        return $max === null || $limit->usage($this->organization) + $adding <= $max;
    }

    /**
     * Answer a policy: allowed, or denied with what to do about it.
     */
    public function authorize(PlanLimit $limit, int $adding = 1): Response
    {
        if ($this->allows($limit, $adding)) {
            return Response::allow();
        }

        if ($this->isReadOnly()) {
            return Response::deny(__('Choose a plan to add to your organization again.'));
        }

        return Response::deny($limit->reachedMessage((int) $this->limitFor($limit)));
    }

    /**
     * Get how much of each limit the organization uses, and its ceiling.
     *
     * @return list<array{key: string, label: string, used: int, max: int|null}>
     */
    public function usage(): array
    {
        return array_map(fn (PlanLimit $limit) => [
            'key' => $limit->value,
            'label' => $limit->label(),
            'used' => $limit->usage($this->organization),
            'max' => $this->limitFor($limit),
        ], PlanLimit::cases());
    }

    /**
     * Describe the organization's standing for the banner every page shows.
     *
     * Null when there is nothing to say: a supplier, an exempt distributor,
     * or one that pays.
     *
     * @return array{state: 'grace'|'read_only', graceEndsAt: string|null}|null
     */
    public function banner(): ?array
    {
        if (! $this->organization->isDistributor() || ! $this->organization->isActive() || $this->organization->billing_exempt) {
            return null;
        }

        if ($this->subscription() !== null) {
            return null;
        }

        if ($this->inGracePeriod()) {
            return ['state' => 'grace', 'graceEndsAt' => $this->organization->billing_grace_ends_at?->toISOString()];
        }

        return ['state' => 'read_only', 'graceEndsAt' => null];
    }

    /**
     * Describe the organization's billing for the pages, which use it to
     * show the banner and say why an add button is missing.
     *
     * Null for an organization plans do not apply to.
     *
     * @return array{banner: array{state: 'grace'|'read_only', graceEndsAt: string|null}|null, limitMessages: array<string, string|null>}|null
     */
    public function summary(): ?array
    {
        if (! $this->organization->isDistributor() || ! $this->organization->isActive()) {
            return null;
        }

        $limitMessages = [];

        foreach (PlanLimit::cases() as $limit) {
            $response = $this->authorize($limit);
            $limitMessages[$limit->value] = $response->allowed() ? null : $response->message();
        }

        return [
            'banner' => $this->banner(),
            'limitMessages' => $limitMessages,
        ];
    }
}
