<?php

namespace Database\Factories;

use App\Enums\OrganizationDocumentType;
use App\Models\Organization;
use App\Models\OrganizationDocumentRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrganizationDocumentRequest>
 */
class OrganizationDocumentRequestFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory()->documentsRequested(),
            'message' => 'Please upload a VAT registration certificate.',
            'requested_types' => [OrganizationDocumentType::VatCertificate],
        ];
    }
}
