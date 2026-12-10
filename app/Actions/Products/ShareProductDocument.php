<?php

namespace App\Actions\Products;

use App\Enums\ProductEventType;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductDocument;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * File a paper already on the platform against more products, without
 * uploading it again.
 *
 * Used by the product page and by the MCP server, so a paper shared either
 * way is written into each product's history the same way.
 */
class ShareProductDocument
{
    public function __construct(protected ReviewProduct $review) {}

    /**
     * Link the paper to each product not holding it yet, and hand back the
     * ones it was linked to.
     *
     * Whoever calls this has already checked the user may update every one
     * of the products.
     *
     * @param  iterable<int, Product>  $products
     * @return array<int, Product>
     */
    public function handle(ProductDocument $document, iterable $products, User $user, Organization $organization): array
    {
        $holding = $document->products()->pluck('products.id')->push($document->product_id)->all();

        $targets = collect($products)
            ->reject(fn (Product $product): bool => in_array($product->id, $holding, true))
            ->unique('id')
            ->values()
            ->all();

        DB::transaction(function () use ($targets, $document, $user, $organization) {
            foreach ($targets as $target) {
                $target->documents()->attach($document->id);

                $target->recordEvent(
                    ProductEventType::DocumentLinked,
                    $user,
                    $organization,
                    changes: ['document' => ['from' => null, 'to' => $document->name]],
                );
            }
        });

        foreach ($targets as $target) {
            $this->review->withdrawAfterEdit($target, $user, $organization);
        }

        return $targets;
    }
}
