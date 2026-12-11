<?php

namespace App\Models;

use App\Enums\ProductDocumentType;
use Carbon\CarbonImmutable;
use Database\Factories\DocumentUploadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A one-time link an AI client sends one file to, made through the MCP
 * server.
 *
 * MCP tool calls carry text, so a file is not sent inside one: the client
 * asks for a link, says what the paper is and which products it belongs to,
 * and then sends the bytes there. Only a hash of the link's secret is kept,
 * so a copy of this table opens nothing.
 *
 * @property int $id
 * @property string $token_hash
 * @property int $organization_id
 * @property int $user_id
 * @property list<int> $product_ids
 * @property ProductDocumentType $type
 * @property string|null $title
 * @property string $file_name
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $used_at
 * @property int|null $product_document_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Organization $organization
 * @property-read User $user
 * @property-read ProductDocument|null $productDocument
 */
#[Fillable(['product_ids', 'type', 'title', 'file_name', 'expires_at'])]
class DocumentUpload extends Model
{
    /** @use HasFactory<DocumentUploadFactory> */
    use HasFactory;

    /**
     * How long a link stays open, in minutes.
     */
    public const int LIFETIME_MINUTES = 60;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'product_ids' => 'array',
            'type' => ProductDocumentType::class,
            'expires_at' => 'immutable_datetime',
            'used_at' => 'immutable_datetime',
        ];
    }

    /**
     * Open a link for one file, and hand back the secret that goes in it.
     *
     * The secret is returned once and never stored.
     *
     * @param  list<int>  $productIds
     * @return array{0: self, 1: string}
     */
    public static function open(User $user, Organization $organization, array $productIds, ProductDocumentType $type, ?string $title, string $fileName): array
    {
        $token = Str::random(64);

        $upload = new self([
            'product_ids' => $productIds,
            'type' => $type,
            'title' => $title,
            'file_name' => $fileName,
            'expires_at' => now()->addMinutes(self::LIFETIME_MINUTES),
        ]);
        $upload->token_hash = self::hash($token);
        $upload->organization()->associate($organization);
        $upload->user()->associate($user);
        $upload->save();

        return [$upload, $token];
    }

    /**
     * Find the open link a secret belongs to: not used and not run out.
     */
    public static function findOpen(string $token): ?self
    {
        return self::query()
            ->where('token_hash', self::hash($token))
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->first();
    }

    /**
     * Hash a link's secret the way it is stored.
     */
    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Narrow the query to links that can no longer be used.
     *
     * @param  Builder<DocumentUpload>  $query
     */
    public function scopeSpent(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereNotNull('used_at')
            ->orWhere('expires_at', '<=', now()));
    }

    /**
     * Get the organization the paper is filed in.
     *
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * Get the person whose AI client opened the link, and who the paper is
     * filed as.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the paper the link was used to file.
     *
     * @return BelongsTo<ProductDocument, $this>
     */
    public function productDocument(): BelongsTo
    {
        return $this->belongsTo(ProductDocument::class);
    }
}
