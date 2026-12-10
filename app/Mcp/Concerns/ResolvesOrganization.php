<?php

namespace App\Mcp\Concerns;

use App\Models\Organization;
use App\Models\Product;
use App\Models\SupplierConnection;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;

/**
 * Find the organization a tool call works in, and the products it reaches.
 *
 * Every tool names its organization by slug, and only ever reaches one the
 * signed-in person belongs to and that has been let in. Within it, products
 * are the ones the organization sees on its product list: its own for a
 * distributor, those assigned to it for a supplier.
 */
trait ResolvesOrganization
{
    /**
     * Get the organization the call names, refusing one the person is not
     * a member of or that has not been approved yet.
     */
    protected function organizationFor(Request $request): Organization
    {
        $request->validate(['organization' => ['required', 'string']]);

        /** @var User $user */
        $user = $request->user();

        $organization = $user->organizations()
            ->where('organizations.slug', (string) $request->get('organization'))
            ->first();

        if ($organization === null) {
            throw ValidationException::withMessages([
                'organization' => 'You are not a member of an organization with that slug. Call list-organizations to see yours.',
            ]);
        }

        if (! $organization->isActive()) {
            throw ValidationException::withMessages([
                'organization' => 'This organization has not been approved yet, so its products cannot be changed.',
            ]);
        }

        return $organization;
    }

    /**
     * Get the products the organization sees.
     *
     * @return HasMany<Product, Organization>|HasManyThrough<Product, SupplierConnection, Organization>
     */
    protected function productsOf(Organization $organization): HasMany|HasManyThrough
    {
        return $organization->isSupplier()
            ? $organization->suppliedProducts()
            : $organization->products();
    }

    /**
     * Get the products with the given ids, refusing any the organization
     * does not see or the person may not change.
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, Product>
     */
    protected function updatableProducts(Request $request, Organization $organization, array $ids, string $attribute = 'product_ids'): Collection
    {
        $products = $this->productsOf($organization)
            ->whereIn('products.id', $ids)
            ->select('products.*')
            ->get()
            ->keyBy('id');

        $missing = array_values(array_diff($ids, $products->keys()->all()));

        if ($missing !== []) {
            throw ValidationException::withMessages([
                $attribute => 'These products are not in this organization: '.implode(', ', $missing).'.',
            ]);
        }

        $refused = $products->reject(fn (Product $product): bool => Gate::forUser($request->user())->allows('update', $product));

        if ($refused->isNotEmpty()) {
            throw ValidationException::withMessages([
                $attribute => 'You may not change these products: '.$refused->keys()->implode(', ').'.',
            ]);
        }

        /** @var Collection<int, Product> */
        return new Collection(array_map(fn (int $id): Product => $products[$id], $ids));
    }
}
