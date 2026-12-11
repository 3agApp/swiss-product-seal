<?php

namespace Database\Factories;

use App\Enums\ProductDocumentType;
use App\Models\DocumentUpload;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<DocumentUpload>
 */
class DocumentUploadFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'token_hash' => DocumentUpload::hash(Str::random(64)),
            'organization_id' => Organization::factory(),
            'user_id' => User::factory(),
            'product_ids' => [],
            'type' => ProductDocumentType::TestReport,
            'title' => null,
            'file_name' => 'test-report.pdf',
            'expires_at' => now()->addHour(),
        ];
    }
}
