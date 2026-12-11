<?php

namespace App\Models;

use App\Enums\PlanLimit;
use Carbon\CarbonImmutable;
use Database\Factories\PlanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Something a distributor can subscribe to, and what it allows.
 *
 * Set up in the admin panel. The Stripe prices are what is actually sold;
 * the amounts kept here are only what the plan page shows beside them.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property string|null $stripe_monthly_price_id
 * @property string|null $stripe_yearly_price_id
 * @property int|null $monthly_price
 * @property int|null $yearly_price
 * @property int|null $max_products
 * @property int|null $max_members
 * @property int|null $max_serial_labels_per_month
 * @property bool $is_active
 * @property int $sort_order
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'name', 'slug', 'description',
    'stripe_monthly_price_id', 'stripe_yearly_price_id', 'monthly_price', 'yearly_price',
    'max_products', 'max_members', 'max_serial_labels_per_month', 'is_active', 'sort_order',
])]
class Plan extends Model
{
    /** @use HasFactory<PlanFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'monthly_price' => 'integer',
            'yearly_price' => 'integer',
            'max_products' => 'integer',
            'max_members' => 'integer',
            'max_serial_labels_per_month' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * Narrow the query to the plans offered to distributors, in order.
     *
     * @param  Builder<Plan>  $query
     */
    public function scopeOffered(Builder $query): void
    {
        $query->where('is_active', true)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Find the plan a Stripe price belongs to, monthly or yearly.
     */
    public static function forStripePrice(?string $price): ?self
    {
        if ($price === null) {
            return null;
        }

        return static::query()
            ->where('stripe_monthly_price_id', $price)
            ->orWhere('stripe_yearly_price_id', $price)
            ->first();
    }

    /**
     * Get the most the plan allows of a thing, or null for no limit.
     */
    public function limitFor(PlanLimit $limit): ?int
    {
        return $this->getAttribute($limit->column());
    }

    /**
     * Get the Stripe price for a billing interval, if the plan offers it.
     */
    public function stripePriceFor(string $interval): ?string
    {
        return $interval === 'yearly' ? $this->stripe_yearly_price_id : $this->stripe_monthly_price_id;
    }
}
