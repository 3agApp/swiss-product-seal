<?php

namespace Database\Factories;

use App\Models\Plan;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Plan>
 */
class PlanFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->randomElement(['Starter', 'Growth', 'Business', 'Enterprise', 'Pro', 'Team']);

        return [
            'name' => $name,
            'slug' => Str::slug($name),
            'description' => 'For distributors getting started.',
            'stripe_monthly_price_id' => 'price_'.Str::random(14),
            'stripe_yearly_price_id' => 'price_'.Str::random(14),
            'monthly_price' => 4900,
            'yearly_price' => 49000,
            'max_products' => 50,
            'max_members' => 3,
            'max_serial_labels_per_month' => 500,
            'is_active' => true,
            'sort_order' => 0,
        ];
    }

    /**
     * Indicate that the plan puts no ceiling on anything.
     */
    public function unlimited(): static
    {
        return $this->state(fn (array $attributes) => [
            'max_products' => null,
            'max_members' => null,
            'max_serial_labels_per_month' => null,
        ]);
    }
}
