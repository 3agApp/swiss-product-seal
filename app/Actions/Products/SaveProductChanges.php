<?php

namespace App\Actions\Products;

use App\Enums\ProductEventType;
use App\Models\Organization;
use App\Models\Product;
use App\Models\User;
use App\Support\ProductChanges;

/**
 * Write validated changes to a product and its translations.
 *
 * Used by the product page and by the MCP server, so a change made either
 * way lands in the history, and withdraws a product under review, the same
 * way.
 */
class SaveProductChanges
{
    public function __construct(protected ReviewProduct $review, protected SaveProductTranslations $saveTranslations) {}

    /**
     * Save the changes and say what actually changed.
     *
     * Whoever calls this has already checked the user may update the
     * product, and validated the attributes the way SaveProductRequest does.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, array{from: string|null, to: string|null}>
     */
    public function handle(Product $product, array $validated, User $user, Organization $organization): array
    {
        $product->update(collect($validated)->except('translations')->all());

        /**
         * Read after the save, so what is recorded is what was written
         * rather than what was submitted: a form sent back untouched is not
         * a change and does not belong in the history -- nor does it
         * withdraw a product that is under review.
         */
        $changes = [
            ...ProductChanges::of($product),
            ...$this->saveTranslations->handle($product, $validated['translations'] ?? []),
        ];

        if ($changes !== []) {
            $product->recordEvent(ProductEventType::Updated, $user, $organization, changes: $changes);

            $this->review->withdrawAfterEdit($product, $user, $organization);
        }

        return $changes;
    }
}
