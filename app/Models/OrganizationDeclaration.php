<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\OrganizationDeclarationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * A signed declaration that what the organization stated is true and that
 * it answers for it.
 *
 * Evidence, so the row records exactly which wording was signed, by whom,
 * when and from where, and a PDF of the page as it was signed is kept
 * beside it. Signing again adds another row rather than changing this one.
 *
 * @property int $id
 * @property int $organization_id
 * @property int|null $user_id
 * @property string $contract_version
 * @property string $signer_name
 * @property string $signer_role
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property string|null $pdf_path
 * @property CarbonImmutable $accepted_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Organization $organization
 * @property-read User|null $user
 */
#[Fillable(['user_id', 'contract_version', 'signer_name', 'signer_role', 'ip_address', 'user_agent', 'pdf_path', 'accepted_at'])]
class OrganizationDeclaration extends Model
{
    /** @use HasFactory<OrganizationDeclarationFactory> */
    use HasFactory;

    /**
     * Take the PDF with the row.
     */
    protected static function booted(): void
    {
        static::deleted(function (OrganizationDeclaration $declaration) {
            if ($declaration->pdf_path !== null) {
                Storage::disk(OrganizationDocument::DISK)->delete($declaration->pdf_path);
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'accepted_at' => 'datetime',
        ];
    }

    /**
     * Get the organization the declaration was made for.
     *
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * Get the user who signed, while there still is one.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
