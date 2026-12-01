<?php

namespace App\Http\Controllers;

use App\Actions\Products\CreateProductVersion;
use App\Http\Requests\Products\StoreProductVersionRequest;
use App\Models\Organization;
use App\Models\Product;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/**
 * The versions of a product: the Tigerbox of 2024, and the one of 2025.
 *
 * Each version is a product of its own, so everything else about one --
 * its papers, its review, its seal, its serials -- is the product pages'.
 * This only adds a version to the family.
 */
class ProductVersionController extends Controller
{
    /**
     * Add a version, copied from the product in the URL, and open it.
     */
    public function store(StoreProductVersionRequest $request, Organization $currentOrganization, Product $product, CreateProductVersion $createVersion): RedirectResponse
    {
        $version = $createVersion->handle(
            $product,
            trim((string) $request->validated('version_label')),
            $request->user(),
            $currentOrganization,
            $request->currentVersionLabel(),
        );

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Version created. Add its barcode and article numbers, and swap out any documents that differ.'),
        ]);

        return to_route('products.edit', [
            'current_organization' => $currentOrganization->slug,
            'product' => $version->id,
        ]);
    }
}
