<?php

namespace Database\Factories;

use App\Enums\Country;
use App\Enums\LegalForm;
use App\Enums\OrganizationStatus;
use App\Enums\OrganizationType;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Organization>
 */
class OrganizationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->company();

        return [
            'name' => $name,
            'slug' => Str::slug($name),
            'type' => OrganizationType::Distributor,
            'status' => OrganizationStatus::Approved,
            /**
             * Most tests are about something other than plans, so an
             * organization they make has no limits. Those about plans opt in
             * with billable().
             */
            'billing_exempt' => true,
        ];
    }

    /**
     * Indicate that plans apply to the organization: no exemption and no
     * grace period, so without a subscription it is read-only.
     */
    public function billable(): static
    {
        return $this->state(fn (array $attributes) => [
            'billing_exempt' => false,
            'billing_grace_ends_at' => null,
        ]);
    }

    /**
     * Indicate that the organization is in the grace period it was given to
     * choose a plan.
     */
    public function inBillingGracePeriod(): static
    {
        return $this->state(fn (array $attributes) => [
            'billing_exempt' => false,
            'billing_grace_ends_at' => now()->addDays(10),
        ]);
    }

    /**
     * Indicate that the organization supplies products to distributors.
     */
    public function supplier(): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => OrganizationType::Supplier,
        ]);
    }

    /**
     * Indicate that the organization has filled in its company profile.
     */
    public function withProfile(): static
    {
        return $this->state(fn (array $attributes) => [
            'street' => 'Tramstrasse 66',
            'address_line_2' => 'Im Walzwerk',
            'postal_code' => '4142',
            'city' => 'Münchenstein',
            'country' => Country::Switzerland,
            'map_url' => 'https://maps.app.goo.gl/abc123XYZ',
            'represented_by' => fake()->name(),
            'phone' => '+41 61 683 47 57',
            'email' => fake()->companyEmail(),
            'website' => 'https://'.fake()->domainName(),
            'vat_number' => 'CHE-103.107.876',
        ]);
    }

    /**
     * Indicate that the organization has not sent its application yet.
     */
    public function draft(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => OrganizationStatus::Draft,
        ]);
    }

    /**
     * Indicate that the organization sent its application and is waiting.
     */
    public function submitted(): static
    {
        return $this->withApplication()->state(fn (array $attributes) => [
            'status' => OrganizationStatus::Submitted,
            'submitted_at' => now(),
        ]);
    }

    /**
     * Indicate that the platform asked the organization for more documents.
     */
    public function documentsRequested(): static
    {
        return $this->withApplication()->state(fn (array $attributes) => [
            'status' => OrganizationStatus::DocumentsRequested,
            'submitted_at' => now()->subDay(),
            'reviewed_at' => now(),
        ]);
    }

    /**
     * Indicate that the platform turned the application down.
     */
    public function rejected(): static
    {
        return $this->withApplication()->state(fn (array $attributes) => [
            'status' => OrganizationStatus::Rejected,
            'submitted_at' => now()->subDay(),
            'reviewed_at' => now(),
            'rejection_reason' => 'We could not verify the company.',
        ]);
    }

    /**
     * Indicate that every application detail has been filled in.
     */
    public function withApplication(): static
    {
        return $this->withProfile()->state(fn (array $attributes) => [
            'legal_name' => $attributes['name'].' AG',
            'legal_form' => LegalForm::Corporation,
            'registration_number' => 'CHE-103.107.876',
            'business_description' => 'Toys and household goods imported from the EU.',
        ]);
    }
}
