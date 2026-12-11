<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ResolvesOrganization;
use App\Models\Brand;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductTemplate;
use App\Support\EditableProduct;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description(<<<'TEXT'
    Read the full details of up to 25 products: every field update-products can change, the translations of the safety texts, and the brands, categories and templates each product may be given. Read a product here before changing it.
    TEXT)]
#[IsReadOnly]
class GetProductDetails extends Tool
{
    use ResolvesOrganization;

    /**
     * The most products one call reads.
     */
    public const int MAX_PRODUCTS = 25;

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): ResponseFactory
    {
        $organization = $this->organizationFor($request);

        $validated = $request->validate([
            'product_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_PRODUCTS],
            'product_ids.*' => ['integer'],
        ]);

        $products = $this->productsOf($organization)
            ->select('products.*')
            ->whereIn('products.id', $validated['product_ids'])
            ->with(['brand', 'category', 'template', 'translations', 'supplierConnection.supplierOrganization'])
            ->orderBy('products.name')
            ->get();

        $brandsByConnection = Brand::query()
            ->whereIn('supplier_connection_id', $products->pluck('supplier_connection_id')->filter()->unique())
            ->orderBy('name')
            ->get()
            ->groupBy('supplier_connection_id');

        $categoriesByOwner = ProductCategory::query()
            ->whereIn('organization_id', $products->pluck('organization_id')->unique())
            ->with(['templates' => fn ($query) => $query->orderBy('name')])
            ->orderBy('name')
            ->get()
            ->groupBy('organization_id')
            ->map(fn ($categories): array => $categories->map(fn (ProductCategory $category): array => [
                'id' => $category->id,
                'name' => $category->name,
                'templates' => $category->templates
                    ->map(fn (ProductTemplate $template): array => ['id' => $template->id, 'name' => $template->name])
                    ->values()
                    ->all(),
            ])->values()->all());

        $gate = Gate::forUser($request->user());

        return Response::structured([
            'products' => $products->map(fn (Product $product): array => [
                'id' => $product->id,
                'can_edit' => $gate->allows('update', $product),
                'review_status' => $product->review_status->value,
                'supplier' => $product->supplierConnection?->supplierOrganization?->name,
                'brand' => $product->brand?->name,
                'category' => $product->category->name,
                'template' => $product->template->name,
                'details' => EditableProduct::values($product),
                'translations' => EditableProduct::translations($product),
                'brand_options' => ($brandsByConnection[$product->supplier_connection_id] ?? collect())
                    ->map(fn (Brand $brand): array => ['id' => $brand->id, 'name' => $brand->name])
                    ->values()
                    ->all(),
                'category_options' => $categoriesByOwner[$product->organization_id] ?? [],
            ])->values()->all(),
        ]);
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'organization' => $schema->string()->description('The organization\'s slug, from list-organizations.')->required(),
            'product_ids' => $schema->array()->items($schema->integer())->description('The products to read, ids from list-products.')->max(self::MAX_PRODUCTS)->required(),
        ];
    }
}
