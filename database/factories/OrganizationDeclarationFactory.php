<?php

namespace Database\Factories;

use App\Models\Organization;
use App\Models\OrganizationDeclaration;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrganizationDeclaration>
 */
class OrganizationDeclarationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory()->submitted(),
            'contract_version' => (string) config('contracts.distributor_declaration.version'),
            'signer_name' => fake()->name(),
            'signer_role' => 'Managing director',
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Pest',
            'accepted_at' => now(),
        ];
    }
}
