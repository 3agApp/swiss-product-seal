<?php

namespace Database\Factories;

use App\Enums\OrganizationDocumentType;
use App\Models\Organization;
use App\Models\OrganizationDocument;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrganizationDocument>
 */
class OrganizationDocumentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'type' => OrganizationDocumentType::CommercialRegisterExtract,
            'name' => 'handelsregisterauszug.pdf',
            'path' => fn (array $attributes) => 'organization-documents/'.$attributes['organization_id'].'/'.fake()->uuid().'.pdf',
            'mime_type' => 'application/pdf',
            'size' => 12345,
        ];
    }

    /**
     * Indicate the kind of document.
     */
    public function ofType(OrganizationDocumentType $type): static
    {
        return $this->state(fn (array $attributes) => ['type' => $type]);
    }
}
