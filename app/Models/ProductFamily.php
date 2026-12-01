<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ProductFamilyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The versions of one product, grouped together.
 *
 * Each version is a product of its own, with its own papers, review, seal
 * and serials. The family only says which products are versions of each
 * other, so a paper that covers several of them can be filed once and the
 * page can step between them.
 *
 * @property int $id
 * @property int $organization_id
 * @property string $name
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Organization $organization
 * @property-read Collection<int, Product> $products
 */
#[Fillable(['organization_id', 'name'])]
class ProductFamily extends Model
{
    /** @use HasFactory<ProductFamilyFactory> */
    use HasFactory;

    /**
     * Get the organization that keeps the family.
     *
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * Get the versions, in the order they were added.
     *
     * @return HasMany<Product, $this>
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class)->orderBy('id');
    }
}
