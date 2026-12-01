<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ProductDocument;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * A paper filed against several versions of a product at once.
 *
 * Renaming, publishing or deleting it changes it for every version holding
 * it, so it is only done by someone allowed to change every one of them.
 */
class SharedDocument
{
    /**
     * Get every version holding the paper, once the user is known to be
     * allowed to do the same thing to each of them.
     *
     * Anyone who may not is pointed at taking the paper off the version in
     * front of them instead, which changes nothing anywhere else.
     *
     * @return Collection<int, Product>
     *
     * @throws ValidationException when one of the versions is not the user's to change.
     */
    public static function versionsAllowing(ProductDocument $document, string $ability): Collection
    {
        $versions = $document->products()->orderBy('products.id')->get();

        foreach ($versions as $version) {
            if (Gate::denies($ability, $version)) {
                throw ValidationException::withMessages([
                    'document' => __('This document is shared with a version you cannot change. Remove it from this version instead.'),
                ]);
            }
        }

        return $versions;
    }
}
