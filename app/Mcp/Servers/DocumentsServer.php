<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\CreateDocumentUploadLinks;
use App\Mcp\Tools\GetProductDetails;
use App\Mcp\Tools\ListBrands;
use App\Mcp\Tools\ListOrganizations;
use App\Mcp\Tools\ListProductDocuments;
use App\Mcp\Tools\ListProducts;
use App\Mcp\Tools\ShareDocument;
use App\Mcp\Tools\UpdateProducts;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Swiss Product Seal')]
#[Version('1.0.0')]
#[Instructions(<<<'TEXT'
    Keep products on Swiss Product Seal up to date: change their details and upload compliance documents, usually for many products of one brand at a time.

    1. Call list-organizations and pick the organization to work in.
    2. Call list-brands, then list-products with a brand_id (or a search) to find the products. Only products with can_file_documents may be given documents.
    3. Call create-document-upload-links with each file, its kind and the products it belongs to, then POST each file to its link as multipart field `file`.
    4. To put a document that is already uploaded on more products, find its id with list-product-documents and call share-document instead of uploading it again.
    5. To change product details (texts, EAN, article numbers, brand, category, translations), read them with get-product-details, then call update-products with only the fields to change.

    You act as the person who connected you, with their permissions. Every change and document is recorded in each product's history under their name.
    TEXT)]
class DocumentsServer extends Server
{
    /**
     * The tools the server offers.
     *
     * @var array<int, class-string<Server\Tool>>
     */
    protected array $tools = [
        ListOrganizations::class,
        ListBrands::class,
        ListProducts::class,
        ListProductDocuments::class,
        GetProductDetails::class,
        UpdateProducts::class,
        CreateDocumentUploadLinks::class,
        ShareDocument::class,
    ];
}
