<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ResolvesOrganization;
use App\Models\Brand;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('List the brands on an organization\'s products, with how many products each has. Use a brand id with list-products to work through one brand.')]
#[IsReadOnly]
class ListBrands extends Tool
{
    use ResolvesOrganization;

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): ResponseFactory
    {
        $organization = $this->organizationFor($request);

        $counts = $this->productsOf($organization)
            ->whereNotNull('products.brand_id')
            ->groupBy('products.brand_id')
            ->selectRaw('products.brand_id as brand_id, count(*) as product_count')
            ->toBase()
            ->pluck('product_count', 'brand_id');

        $brands = Brand::query()
            ->whereIn('id', $counts->keys())
            ->orderBy('name')
            ->get()
            ->map(fn (Brand $brand): array => [
                'id' => $brand->id,
                'name' => $brand->name,
                'product_count' => (int) $counts[$brand->id],
            ])
            ->values()
            ->all();

        return Response::structured(['brands' => $brands]);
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
        ];
    }
}
