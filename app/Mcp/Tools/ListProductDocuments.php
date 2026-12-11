<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ResolvesOrganization;
use App\Models\ProductDocument;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('List the documents filed against one product, with the other products each one is also filed against. A document id can be passed to share-document to file it against more products without uploading it again.')]
#[IsReadOnly]
class ListProductDocuments extends Tool
{
    use ResolvesOrganization;

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): ResponseFactory
    {
        $organization = $this->organizationFor($request);

        $validated = $request->validate(['product_id' => ['required', 'integer']]);

        $product = $this->productsOf($organization)
            ->select('products.*')
            ->with('documents.products:products.id')
            ->where('products.id', (int) $validated['product_id'])
            ->first();

        if ($product === null) {
            throw ValidationException::withMessages(['product_id' => 'This product is not in this organization.']);
        }

        return Response::structured([
            'product_id' => $product->id,
            'documents' => $product->documents
                ->map(fn (ProductDocument $document): array => [
                    'id' => $document->id,
                    'type' => $document->type->value,
                    'title' => $document->title,
                    'file_name' => $document->name,
                    'uploaded_at' => $document->created_at?->toIso8601String(),
                    'product_ids' => $document->products->modelKeys(),
                ])
                ->values()
                ->all(),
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
            'product_id' => $schema->integer()->description('The product, an id from list-products.')->required(),
        ];
    }
}
