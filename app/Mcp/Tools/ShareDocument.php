<?php

namespace App\Mcp\Tools;

use App\Actions\Products\ShareProductDocument;
use App\Mcp\Concerns\ResolvesOrganization;
use App\Models\Product;
use App\Models\ProductDocument;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('File a document that is already on Swiss Product Seal against more products, without uploading it again. Products already holding it are left as they are.')]
#[IsIdempotent]
class ShareDocument extends Tool
{
    use ResolvesOrganization;

    /**
     * The most products one call files the document against.
     */
    public const int MAX_PRODUCTS = 500;

    public function __construct(protected ShareProductDocument $share) {}

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): ResponseFactory
    {
        $organization = $this->organizationFor($request);

        $validated = $request->validate([
            'document_id' => ['required', 'integer'],
            'product_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_PRODUCTS],
            'product_ids.*' => ['integer', 'distinct'],
        ]);

        $visible = $this->productsOf($organization)->select('products.id');

        $document = ProductDocument::query()
            ->whereHas('products', fn ($query) => $query->whereIn('products.id', $visible))
            ->whereKey((int) $validated['document_id'])
            ->first();

        if ($document === null) {
            throw ValidationException::withMessages(['document_id' => 'This document is not on any product in this organization.']);
        }

        $products = $this->updatableProducts($request, $organization, array_map('intval', $validated['product_ids']));

        /** @var User $user */
        $user = $request->user();

        $shared = $this->share->handle($document, $products, $user, $organization);

        return Response::structured([
            'document_id' => $document->id,
            'filed_against' => array_map(fn (Product $product): int => $product->id, $shared),
            'already_had_it' => array_values(array_diff($products->modelKeys(), array_map(fn (Product $product): int => $product->id, $shared))),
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
            'document_id' => $schema->integer()->description('The document, an id from list-product-documents.')->required(),
            'product_ids' => $schema->array()->items($schema->integer())->description('The products to file it against, ids from list-products.')->required(),
        ];
    }
}
