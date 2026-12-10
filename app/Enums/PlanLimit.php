<?php

namespace App\Enums;

use App\Models\Organization;

/**
 * A thing a plan puts a ceiling on.
 *
 * Each case names the plans column that holds its ceiling and counts what
 * an organization already has, so adding a limit is one case here and one
 * column on the plans table.
 */
enum PlanLimit: string
{
    case Products = 'products';
    case Members = 'members';

    /**
     * Get the plans column that holds the ceiling.
     */
    public function column(): string
    {
        return match ($this) {
            self::Products => 'max_products',
            self::Members => 'max_members',
        };
    }

    /**
     * Get the permission a member needs to add to what the limit counts.
     */
    public function permission(): OrganizationPermission
    {
        return match ($this) {
            self::Products => OrganizationPermission::CreateProduct,
            self::Members => OrganizationPermission::CreateInvitation,
        };
    }

    /**
     * Get the display label for the limit.
     */
    public function label(): string
    {
        return match ($this) {
            self::Products => __('Products'),
            self::Members => __('Team members'),
        };
    }

    /**
     * Count how much of it the organization already uses.
     *
     * A pending invitation holds a seat: accepting it is not a choice the
     * organization makes again, so it is counted when it is sent.
     */
    public function usage(Organization $organization): int
    {
        return match ($this) {
            self::Products => $organization->products()->count(),
            self::Members => $organization->memberships()->count()
                + $organization->invitations()
                    ->whereNull('accepted_at')
                    ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                    ->count(),
        };
    }

    /**
     * Get the message shown when the ceiling has been reached.
     */
    public function reachedMessage(int $max): string
    {
        return match ($this) {
            self::Products => trans_choice('Your plan allows :count product. Upgrade your plan to add more.|Your plan allows :count products. Upgrade your plan to add more.', $max),
            self::Members => trans_choice('Your plan allows :count team member. Upgrade your plan to add more.|Your plan allows :count team members. Upgrade your plan to add more.', $max),
        };
    }
}
