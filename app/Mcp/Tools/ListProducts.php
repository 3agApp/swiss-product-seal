<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ResolvesOrganization;
use App\Models\Product;
use App\Models\ProductDocument;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('List an organization\'s products, 100 a page, optionally only one brand\'s or only those matching a search (name, version, EAN or article number). Each product says which kinds of document it already has, and whether you may file documents against it.')]
#[IsReadOnly]
class ListProducts extends Tool
{
    use ResolvesOrganization;

    /**
     * Products a page.
     */
    public const int PER_PAGE = 100;

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): ResponseFactory
    {
        $organization = $this->organizationFor($request);

        $validated = $request->validate([
            'brand_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $products = $this->productsOf($organization)
            ->select('products.*')
            ->with(['brand', 'documents:product_documents.id,product_documents.type'])
            ->when($validated['brand_id'] ?? null, fn ($query, int $brandId) => $query->where('products.brand_id', $brandId))
            ->when(filled($validated['search'] ?? null), fn ($query) => $query->matching((string) $validated['search']))
            ->orderBy('products.name')
            ->orderBy('products.id')
            ->paginate(self::PER_PAGE, page: (int) ($validated['page'] ?? 1));

        $gate = Gate::forUser($request->user());

        return Response::structured([
            'products' => collect($products->items())
                ->map(fn (Product $product): array => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'version_label' => $product->version_label,
                    'brand' => $product->brand?->name,
                    'ean' => $product->ean,
                    'internal_article_number' => $product->internal_article_number,
                    'supplier_article_number' => $product->supplier_article_number,
                    'document_types' => $product->documents
                        ->map(fn (ProductDocument $document): string => $document->type->value)
                        ->unique()
                        ->values()
                        ->all(),
                    'can_file_documents' => $gate->allows('update', $product),
                ])
                ->all(),
            'page' => $products->currentPage(),
            'last_page' => $products->lastPage(),
            'total' => $products->total(),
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
            'brand_id' => $schema->integer()->description('Only this brand\'s products, an id from list-brands.'),
            'search' => $schema->string()->description('Only products whose name, version, EAN or article number contains this.'),
            'page' => $schema->integer()->description('The page to read, from 1.')->min(1),
        ];
    }
}
