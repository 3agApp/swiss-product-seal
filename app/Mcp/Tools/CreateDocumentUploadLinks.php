<?php

namespace App\Mcp\Tools;

use App\Enums\ProductDocumentType;
use App\Http\Requests\Products\SaveProductDocumentRequest;
use App\Mcp\Concerns\ResolvesOrganization;
use App\Models\DocumentUpload;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(<<<'TEXT'
    Get one-time upload links for up to 50 files, each to be filed as one kind of document against one or more products (for example every product of a brand that a certificate covers).

    Send each file to its link as a multipart POST with the file in the field `file`, for example `curl -F "file=@/path/to/report.pdf" "<upload_url>"`. Links work once and run out after an hour. The document appears on the products as soon as its upload succeeds.

    Accepted files: PDF, PNG, JPEG, WebP, HEIC, Word and Excel, up to 10 MB. A product image must be a picture.
    TEXT)]
class CreateDocumentUploadLinks extends Tool
{
    use ResolvesOrganization;

    /**
     * The most links one call hands out.
     */
    public const int MAX_FILES = 50;

    /**
     * The most products one file may be filed against.
     */
    public const int MAX_PRODUCTS_PER_FILE = 500;

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): ResponseFactory
    {
        $organization = $this->organizationFor($request);

        $validated = $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:'.self::MAX_FILES],
            'files.*.file_name' => ['required', 'string', 'max:255'],
            'files.*.type' => ['required', Rule::enum(ProductDocumentType::class)],
            'files.*.title' => ['nullable', 'string', 'max:255'],
            'files.*.product_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_PRODUCTS_PER_FILE],
            'files.*.product_ids.*' => ['integer'],
        ]);

        /** @var list<array{file_name: string, type: string, title?: string|null, product_ids: list<int>}> $files */
        $files = array_values($validated['files']);

        $this->ensureKindsAreAccepted($files);

        $productIds = array_values(array_unique(array_merge(...array_map(
            fn (array $file): array => array_map('intval', $file['product_ids']),
            $files,
        ))));

        $this->updatableProducts($request, $organization, $productIds);

        /** @var User $user */
        $user = $request->user();
        $links = [];

        foreach ($files as $file) {
            [$upload, $token] = DocumentUpload::open(
                $user,
                $organization,
                array_values(array_unique(array_map('intval', $file['product_ids']))),
                ProductDocumentType::from($file['type']),
                filled($file['title'] ?? null) ? trim((string) $file['title']) : null,
                $file['file_name'],
            );

            $links[] = [
                'file_name' => $file['file_name'],
                'upload_url' => route('mcp.document-uploads.store', ['token' => $token]),
                'expires_at' => $upload->expires_at->toIso8601String(),
            ];
        }

        return Response::structured([
            'method' => 'POST',
            'field' => 'file',
            'links' => $links,
        ]);
    }

    /**
     * Refuse a file whose name says it is a kind that would be refused on
     * upload anyway, before a link is made for it.
     *
     * @param  list<array{file_name: string, type: string, title?: string|null, product_ids: list<int>}>  $files
     */
    protected function ensureKindsAreAccepted(array $files): void
    {
        $errors = [];

        foreach ($files as $index => $file) {
            $extension = strtolower(pathinfo($file['file_name'], PATHINFO_EXTENSION));

            $accepted = $file['type'] === ProductDocumentType::ProductImage->value
                ? SaveProductDocumentRequest::PRODUCT_IMAGE_KINDS
                : SaveProductDocumentRequest::ACCEPTED_KINDS;

            if (! in_array($extension, $accepted, true)) {
                $errors["files.{$index}.file_name"] = "{$file['file_name']} cannot be filed as this kind of document. Accepted: ".implode(', ', $accepted).'.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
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
            'files' => $schema->array()
                ->description('One entry per file to upload.')
                ->items($schema->object([
                    'file_name' => $schema->string()->description('The file\'s name, with its extension. Shown on the document and used for downloads.')->required(),
                    'type' => $schema->string()->enum(array_map(fn (ProductDocumentType $type): string => $type->value, ProductDocumentType::cases()))->description('What kind of document it is.')->required(),
                    'title' => $schema->string()->description('An optional title, such as "EN 71-3 test report 2026".'),
                    'product_ids' => $schema->array()->items($schema->integer())->description('The products to file it against, ids from list-products.')->required(),
                ]))
                ->min(1)
                ->max(self::MAX_FILES)
                ->required(),
        ];
    }
}
