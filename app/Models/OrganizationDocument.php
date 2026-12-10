<?php

namespace App\Models;

use App\Enums\OrganizationDocumentType;
use Carbon\CarbonImmutable;
use Database\Factories\OrganizationDocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * A paper a distributor filed with its application: the commercial register
 * extract, the signatory's ID, anything the reviewer asked for.
 *
 * Kept on the same private disk as product papers. It names people and
 * carries copies of their identity documents, so it is only ever handed to
 * the organization's own managers and to the platform admin.
 *
 * @property int $id
 * @property int $organization_id
 * @property int|null $document_request_id
 * @property OrganizationDocumentType $type
 * @property string $name
 * @property string $path
 * @property string $mime_type
 * @property int $size
 * @property int|null $uploaded_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Organization $organization
 * @property-read OrganizationDocumentRequest|null $documentRequest
 * @property-read User|null $uploader
 */
#[Fillable(['document_request_id', 'type', 'name', 'path', 'mime_type', 'size', 'uploaded_by'])]
class OrganizationDocument extends Model
{
    /** @use HasFactory<OrganizationDocumentFactory> */
    use HasFactory;

    /**
     * The disk the files are kept on.
     */
    public const string DISK = ProductDocument::DISK;

    /**
     * The directory one organization's application papers are kept in.
     */
    public static function directoryFor(Organization $organization): string
    {
        return "organization-documents/{$organization->id}";
    }

    /**
     * Take the file with the row.
     */
    protected static function booted(): void
    {
        static::deleted(function (OrganizationDocument $document) {
            Storage::disk(self::DISK)->delete($document->path);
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
            'type' => OrganizationDocumentType::class,
            'size' => 'integer',
        ];
    }

    /**
     * Get the organization that filed the document.
     *
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * Get the request for more documents this one answered, if any.
     *
     * @return BelongsTo<OrganizationDocumentRequest, $this>
     */
    public function documentRequest(): BelongsTo
    {
        return $this->belongsTo(OrganizationDocumentRequest::class, 'document_request_id');
    }

    /**
     * Get the user who uploaded the document, while there still is one.
     *
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
