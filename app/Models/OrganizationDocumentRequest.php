<?php

namespace App\Models;

use App\Enums\OrganizationDocumentType;
use Carbon\CarbonImmutable;
use Database\Factories\OrganizationDocumentRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * The platform admin asking an applicant for more before deciding.
 *
 * Fulfilled once the applicant sends the application again, so the history
 * of what was asked and when stays readable on the organization.
 *
 * @property int $id
 * @property int $organization_id
 * @property string $message
 * @property Collection<int, OrganizationDocumentType>|null $requested_types
 * @property CarbonImmutable|null $fulfilled_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Organization $organization
 * @property-read \Illuminate\Database\Eloquent\Collection<int, OrganizationDocument> $documents
 */
#[Fillable(['message', 'requested_types', 'fulfilled_at'])]
class OrganizationDocumentRequest extends Model
{
    /** @use HasFactory<OrganizationDocumentRequestFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'requested_types' => AsEnumCollection::of(OrganizationDocumentType::class),
            'fulfilled_at' => 'datetime',
        ];
    }

    /**
     * Get the organization that was asked.
     *
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * Get the documents uploaded in answer.
     *
     * @return HasMany<OrganizationDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(OrganizationDocument::class, 'document_request_id');
    }
}
