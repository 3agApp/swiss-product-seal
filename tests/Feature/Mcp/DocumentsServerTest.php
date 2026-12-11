<?php

use App\Actions\Products\FileProductDocuments;
use App\Enums\OrganizationRole;
use App\Enums\ProductDocumentType;
use App\Enums\ProductEventType;
use App\Enums\TranslationSource;
use App\Mcp\Servers\DocumentsServer;
use App\Mcp\Tools\CreateDocumentUploadLinks;
use App\Mcp\Tools\GetProductDetails;
use App\Mcp\Tools\ListBrands;
use App\Mcp\Tools\ListOrganizations;
use App\Mcp\Tools\ListProductDocuments;
use App\Mcp\Tools\ListProducts;
use App\Mcp\Tools\ShareDocument;
use App\Mcp\Tools\UpdateProducts;
use App\Models\Brand;
use App\Models\DocumentUpload;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductDocument;
use App\Models\ProductFamily;
use App\Models\ProductTranslation;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\Fluent\AssertableJson;

beforeEach(fn () => Storage::fake(ProductDocument::DISK));

/**
 * A distributor with two products of one brand and one of another.
 *
 * @return array{0: User, 1: Organization, 2: Brand, 3: Product, 4: Product, 5: Product}
 */
function distributorWithBrands(OrganizationRole $role = OrganizationRole::Owner): array
{
    [$user, $organization] = newOrganizationMember($role);
    $connection = newSupplierConnection($organization);

    $toys = Brand::factory()->for($connection)->create(['name' => 'Nordwind Toys']);
    $garden = Brand::factory()->for($connection)->create(['name' => 'Nordwind Garden']);

    $first = Product::factory()->for($organization)->create(['name' => 'Building Set', 'brand_id' => $toys->id]);
    $second = Product::factory()->for($organization)->create(['name' => 'Puzzle', 'brand_id' => $toys->id]);
    $other = Product::factory()->for($organization)->create(['name' => 'Watering Can', 'brand_id' => $garden->id]);

    return [$user, $organization, $toys, $first, $second, $other];
}

/**
 * Pull the upload link's secret out of the URL a tool handed back.
 */
function uploadUrlPath(string $url): string
{
    return (string) parse_url($url, PHP_URL_PATH);
}

test('the server needs a signed-in client', function () {
    $this->postJson('/mcp/documents', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
        ->assertUnauthorized();
});

test('a client sees only the organizations its person belongs to', function () {
    [$user, $organization] = newOrganizationMember();
    Organization::factory()->create(['name' => 'Someone Else AG']);

    DocumentsServer::actingAs($user)
        ->tool(ListOrganizations::class)
        ->assertOk()
        ->assertSee($organization->slug)
        ->assertDontSee('Someone Else AG');
});

test('a brand\'s products can be listed, and another organization\'s cannot', function () {
    [$user, $organization, $toys, $first, $second, $other] = distributorWithBrands();
    [, $stranger] = newOrganizationMember();

    DocumentsServer::actingAs($user)
        ->tool(ListBrands::class, ['organization' => $organization->slug])
        ->assertOk()
        ->assertSee(['Nordwind Toys', 'Nordwind Garden']);

    DocumentsServer::actingAs($user)
        ->tool(ListProducts::class, ['organization' => $organization->slug, 'brand_id' => $toys->id])
        ->assertOk()
        ->assertSee(['Building Set', 'Puzzle'])
        ->assertDontSee('Watering Can');

    DocumentsServer::actingAs($user)
        ->tool(ListProducts::class, ['organization' => $stranger->slug])
        ->assertHasErrors(['You are not a member of an organization with that slug.']);
});

test('a brand\'s products get a document through an upload link, filed and recorded on each', function () {
    [$user, $organization, , $first, $second, $other] = distributorWithBrands();

    $response = DocumentsServer::actingAs($user)
        ->tool(CreateDocumentUploadLinks::class, [
            'organization' => $organization->slug,
            'files' => [[
                'file_name' => 'en71-report.pdf',
                'type' => ProductDocumentType::TestReport->value,
                'title' => 'EN 71-3 test report',
                'product_ids' => [$first->id, $second->id],
            ]],
        ])
        ->assertOk();

    $upload = DocumentUpload::sole();
    expect($upload->product_ids)->toBe([$first->id, $second->id]);

    $url = null;
    $response->assertStructuredContent(function (AssertableJson $json) use (&$url) {
        $json->where('method', 'POST')
            ->where('field', 'file')
            ->has('links', 1, function (AssertableJson $link) use (&$url) {
                $link->where('file_name', 'en71-report.pdf')->has('expires_at')->has('upload_url');
                $url = $link->toArray()['upload_url'];
            });
    });

    $this->post(uploadUrlPath($url), ['file' => UploadedFile::fake()->create('en71-report.pdf', 200, 'application/pdf')])
        ->assertCreated();

    $document = ProductDocument::sole();

    expect($document->title)->toBe('EN 71-3 test report')
        ->and($document->type)->toBe(ProductDocumentType::TestReport)
        ->and($document->uploaded_by)->toBe($user->id)
        ->and($document->products()->pluck('products.id')->sort()->values()->all())->toBe([$first->id, $second->id])
        ->and($first->events()->where('type', ProductEventType::DocumentUploaded)->count())->toBe(1)
        ->and($second->events()->where('type', ProductEventType::DocumentUploaded)->count())->toBe(1)
        ->and($other->documents()->count())->toBe(0)
        ->and($upload->fresh()->product_document_id)->toBe($document->id);

    Storage::disk(ProductDocument::DISK)->assertExists($document->path);

    $this->post(uploadUrlPath($url), ['file' => UploadedFile::fake()->create('again.pdf', 200, 'application/pdf')])
        ->assertNotFound();

    expect(ProductDocument::count())->toBe(1);
});

test('one product can get several documents in one call', function () {
    [$user, $organization, , $first] = distributorWithBrands();

    DocumentsServer::actingAs($user)
        ->tool(CreateDocumentUploadLinks::class, [
            'organization' => $organization->slug,
            'files' => [
                ['file_name' => 'report.pdf', 'type' => 'test_report', 'product_ids' => [$first->id]],
                ['file_name' => 'declaration.pdf', 'type' => 'declaration_of_conformity', 'product_ids' => [$first->id]],
            ],
        ])
        ->assertOk();

    expect(DocumentUpload::count())->toBe(2);
});

test('no link is handed out for a product the person may not change, or one in another organization', function () {
    [$member, $organization, , $first] = distributorWithBrands(OrganizationRole::Member);
    [, $stranger] = newOrganizationMember();
    $theirs = Product::factory()->for($stranger)->create();

    $files = fn (int $productId) => [
        'organization' => $organization->slug,
        'files' => [['file_name' => 'report.pdf', 'type' => 'test_report', 'product_ids' => [$productId]]],
    ];

    DocumentsServer::actingAs($member)
        ->tool(CreateDocumentUploadLinks::class, $files($first->id))
        ->assertHasErrors(["You may not change these products: {$first->id}."]);

    DocumentsServer::actingAs($member)
        ->tool(CreateDocumentUploadLinks::class, $files($theirs->id))
        ->assertHasErrors(["These products are not in this organization: {$theirs->id}."]);

    expect(DocumentUpload::count())->toBe(0);
});

test('a file that cannot be that kind of document is refused before a link is made', function () {
    [$user, $organization, , $first] = distributorWithBrands();

    DocumentsServer::actingAs($user)
        ->tool(CreateDocumentUploadLinks::class, [
            'organization' => $organization->slug,
            'files' => [['file_name' => 'manual.pdf', 'type' => 'product_image', 'product_ids' => [$first->id]]],
        ])
        ->assertHasErrors(['manual.pdf cannot be filed as this kind of document.']);

    expect(DocumentUpload::count())->toBe(0);
});

test('a refused file leaves the link open, and a link that has run out takes nothing', function () {
    [$user, $organization, , $first] = distributorWithBrands();

    [, $token] = DocumentUpload::open($user, $organization, [$first->id], ProductDocumentType::ProductImage, null, 'front.png');

    $this->post("/mcp/uploads/{$token}", ['file' => UploadedFile::fake()->create('front.png', 100, 'application/pdf')])
        ->assertUnprocessable();

    $this->post("/mcp/uploads/{$token}", ['file' => UploadedFile::fake()->image('front.png')])
        ->assertCreated();

    [, $expired] = DocumentUpload::open($user, $organization, [$first->id], ProductDocumentType::TestReport, null, 'late.pdf');
    $this->travel(DocumentUpload::LIFETIME_MINUTES + 1)->minutes();

    $this->post("/mcp/uploads/{$expired}", ['file' => UploadedFile::fake()->create('late.pdf', 100, 'application/pdf')])
        ->assertNotFound();

    expect(ProductDocument::count())->toBe(1);
});

test('a link stays open when filing the file fails, so it can be sent again', function () {
    [$user, $organization, , $first] = distributorWithBrands();

    [, $token] = DocumentUpload::open($user, $organization, [$first->id], ProductDocumentType::TestReport, null, 'report.pdf');

    $this->mock(FileProductDocuments::class)
        ->shouldReceive('handle')
        ->andThrow(new RuntimeException('The uploaded file could not be written.'));

    $this->withoutExceptionHandling();

    expect(fn () => $this->post("/mcp/uploads/{$token}", ['file' => UploadedFile::fake()->create('report.pdf', 100, 'application/pdf')]))
        ->toThrow(RuntimeException::class);

    expect(DocumentUpload::findOpen($token))->not->toBeNull();
});

test('a link stops working for someone who lost the right to change the products', function () {
    [$user, $organization, , $first] = distributorWithBrands(OrganizationRole::Admin);

    [, $token] = DocumentUpload::open($user, $organization, [$first->id], ProductDocumentType::TestReport, null, 'report.pdf');

    $organization->members()->updateExistingPivot($user->id, ['role' => OrganizationRole::Member->value]);

    $this->post("/mcp/uploads/{$token}", ['file' => UploadedFile::fake()->create('report.pdf', 100, 'application/pdf')])
        ->assertForbidden();

    expect(ProductDocument::count())->toBe(0);
});

test('a document already uploaded is shared with more products without uploading it again', function () {
    [$user, $organization, , $first, $second, $other] = distributorWithBrands();

    $document = ProductDocument::factory()->for($first)->create();

    DocumentsServer::actingAs($user)
        ->tool(ListProductDocuments::class, ['organization' => $organization->slug, 'product_id' => $first->id])
        ->assertOk()
        ->assertSee($document->name);

    DocumentsServer::actingAs($user)
        ->tool(ShareDocument::class, [
            'organization' => $organization->slug,
            'document_id' => $document->id,
            'product_ids' => [$first->id, $second->id, $other->id],
        ])
        ->assertOk()
        ->assertStructuredContent([
            'document_id' => $document->id,
            'filed_against' => [$second->id, $other->id],
            'already_had_it' => [$first->id],
        ]);

    expect($document->products()->count())->toBe(3)
        ->and($second->events()->where('type', ProductEventType::DocumentLinked)->count())->toBe(1);
});

test('a document from another organization cannot be shared', function () {
    [$user, $organization, , $first] = distributorWithBrands();
    [, $stranger] = newOrganizationMember();
    $theirs = Product::factory()->for($stranger)->create();
    $document = ProductDocument::factory()->for($theirs)->create();

    DocumentsServer::actingAs($user)
        ->tool(ShareDocument::class, [
            'organization' => $organization->slug,
            'document_id' => $document->id,
            'product_ids' => [$first->id],
        ])
        ->assertHasErrors(['This document is not on any product in this organization.']);

    expect($first->documents()->count())->toBe(0);
});

test('an AI client can find the sign-in, register itself and be shown the consent page', function () {
    $this->getJson('/.well-known/oauth-protected-resource/mcp/documents')
        ->assertOk()
        ->assertJsonPath('resource', url('/mcp/documents'));

    $this->getJson('/.well-known/oauth-authorization-server')
        ->assertOk()
        ->assertJsonPath('authorization_endpoint', url('/oauth/authorize'));

    $client = $this->postJson('/oauth/register', [
        'client_name' => 'Claude',
        'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
    ])->assertSuccessful()->json();

    [$user] = newOrganizationMember();

    $this->actingAs($user)
        ->get('/oauth/authorize?'.http_build_query([
            'client_id' => $client['client_id'],
            'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
            'response_type' => 'code',
            'scope' => 'mcp:use',
            'state' => 'state',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('a', 64), true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]))
        ->assertOk()
        ->assertSee('Claude');
});

test('a document taken off the product it was uploaded to can be shared back to it', function () {
    [$user, $organization, , $first, $second] = distributorWithBrands();

    $document = ProductDocument::factory()->for($first)->create();
    $second->documents()->attach($document);
    $first->documents()->detach($document);

    DocumentsServer::actingAs($user)
        ->tool(ShareDocument::class, [
            'organization' => $organization->slug,
            'document_id' => $document->id,
            'product_ids' => [$first->id],
        ])
        ->assertOk()
        ->assertStructuredContent([
            'document_id' => $document->id,
            'filed_against' => [$first->id],
            'already_had_it' => [],
        ]);

    expect($first->documents()->whereKey($document->id)->exists())->toBeTrue();
});

test('a product\'s details are read with the brands and templates it may be given', function () {
    [$user, $organization, $toys, $first] = distributorWithBrands();
    [, $stranger] = newOrganizationMember();
    $theirs = Product::factory()->for($stranger)->create();

    DocumentsServer::actingAs($user)
        ->tool(GetProductDetails::class, ['organization' => $organization->slug, 'product_ids' => [$first->id, $theirs->id]])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->has('products', 1)
            ->where('products.0.id', $first->id)
            ->where('products.0.can_edit', true)
            ->where('products.0.details.name', 'Building Set')
            ->where('products.0.details.brand_id', $toys->id)
            ->where('products.0.brand_options', fn ($brands) => collect($brands)->pluck('name')->sort()->values()->all() === ['Nordwind Garden', 'Nordwind Toys'])
            ->where('products.0.category_options', fn ($categories) => collect($categories)->pluck('templates')->flatten(1)->pluck('id')->contains($first->product_template_id))
            ->etc());
});

test('a brand\'s products are changed in one call, keeping what was not mentioned', function () {
    [$user, $organization, , $first, $second, $other] = distributorWithBrands();
    $first->update(['text_locale' => 'de', 'ean' => '7612345678900', 'warning_text' => 'Alt']);
    $second->update(['text_locale' => 'de', 'warning_text' => 'Alt']);
    ProductTranslation::factory()->for($first)->create([
        'locale' => 'fr',
        'safety_notice' => 'Notice existante',
        'warning_text' => 'Ancien avertissement',
    ]);

    DocumentsServer::actingAs($user)
        ->tool(UpdateProducts::class, [
            'organization' => $organization->slug,
            'products' => [
                [
                    'product_id' => $first->id,
                    'changes' => ['warning_text' => 'Nicht für Kinder unter 3 Jahren.'],
                    'translations' => ['fr' => ['warning_text' => 'Ne convient pas aux enfants de moins de 3 ans.']],
                ],
                ['product_id' => $second->id, 'changes' => ['warning_text' => 'Nicht für Kinder unter 3 Jahren.', 'customs_tariff_number' => '9503.00.75']],
            ],
        ])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->has('updated', 2)
            ->where('unchanged', [])
            ->etc());

    $first->refresh()->load('translations');
    $french = $first->translations->sole();

    expect($first->warning_text)->toBe('Nicht für Kinder unter 3 Jahren.')
        ->and($first->ean)->toBe('7612345678900')
        ->and($first->name)->toBe('Building Set')
        ->and($french->warning_text)->toBe('Ne convient pas aux enfants de moins de 3 ans.')
        ->and($french->safety_notice)->toBe('Notice existante')
        ->and($french->source)->toBe(TranslationSource::Ai)
        ->and($second->fresh()->customs_tariff_number)->toBe('95030075')
        ->and($other->fresh()->warning_text)->not->toBe('Nicht für Kinder unter 3 Jahren.')
        ->and($first->events()->where('type', ProductEventType::Updated)->sole()->user_id)->toBe($user->id);
});

test('when one product\'s change is refused, none is made', function () {
    [$user, $organization, , $first, $second] = distributorWithBrands();

    DocumentsServer::actingAs($user)
        ->tool(UpdateProducts::class, [
            'organization' => $organization->slug,
            'products' => [
                ['product_id' => $first->id, 'changes' => ['age_grading' => '3+']],
                ['product_id' => $second->id, 'changes' => ['ean' => '123']],
            ],
        ])
        ->assertHasErrors(["Product {$second->id}: The EAN/barcode must be 8, 12, 13, or 14 digits."]);

    expect($first->fresh()->age_grading)->not->toBe('3+')
        ->and($first->events()->where('type', ProductEventType::Updated)->exists())->toBeFalse();
});

test('a change already in place is reported as unchanged and leaves no history', function () {
    [$user, $organization, , $first] = distributorWithBrands();

    DocumentsServer::actingAs($user)
        ->tool(UpdateProducts::class, [
            'organization' => $organization->slug,
            'products' => [['product_id' => $first->id, 'changes' => ['name' => 'Building Set']]],
        ])
        ->assertOk()
        ->assertStructuredContent(['updated' => [], 'unchanged' => [$first->id]]);

    expect($first->events()->where('type', ProductEventType::Updated)->exists())->toBeFalse();
});

test('products cannot be changed without the right, nor moved to another supplier', function () {
    [$member, $organization, , $first] = distributorWithBrands(OrganizationRole::Member);

    DocumentsServer::actingAs($member)
        ->tool(UpdateProducts::class, [
            'organization' => $organization->slug,
            'products' => [['product_id' => $first->id, 'changes' => ['name' => 'Renamed']]],
        ])
        ->assertHasErrors(["You may not change these products: {$first->id}."]);

    [$owner, $own, , $mine] = distributorWithBrands();

    DocumentsServer::actingAs($owner)
        ->tool(UpdateProducts::class, [
            'organization' => $own->slug,
            'products' => [['product_id' => $mine->id, 'changes' => ['supplier_connection_id' => 999]]],
        ])
        ->assertHasErrors(['Only these fields can be changed:']);

    expect($first->fresh()->name)->toBe('Building Set');
});

test('one call cannot give two versions of a product the same name', function () {
    [$user, $organization] = newOrganizationMember();
    $family = ProductFamily::factory()->for($organization)->create();
    $blue = Product::factory()->for($organization)->create(['product_family_id' => $family->id, 'version_label' => 'Blue']);
    $red = Product::factory()->for($organization)->create(['product_family_id' => $family->id, 'version_label' => 'Red']);

    DocumentsServer::actingAs($user)
        ->tool(UpdateProducts::class, [
            'organization' => $organization->slug,
            'products' => [
                ['product_id' => $blue->id, 'changes' => ['version_label' => 'Green']],
                ['product_id' => $red->id, 'changes' => ['version_label' => ' green ']],
            ],
        ])
        ->assertHasErrors(["Product {$red->id}: product {$blue->id} is a version of the same product and would have this name too."]);

    expect($blue->fresh()->version_label)->toBe('Blue')
        ->and($red->fresh()->version_label)->toBe('Red');
});

test('a blank or padded value is saved the way the product page saves it', function () {
    [$user, $organization, , $first] = distributorWithBrands();
    $first->update(['warning_text' => null]);

    DocumentsServer::actingAs($user)
        ->tool(UpdateProducts::class, [
            'organization' => $organization->slug,
            'products' => [['product_id' => $first->id, 'changes' => ['warning_text' => '  ', 'age_grading' => ' 3+ ']]],
        ])
        ->assertOk()
        ->assertStructuredContent(['updated' => [['product_id' => $first->id, 'changed' => ['age_grading']]], 'unchanged' => []]);

    expect($first->fresh()->warning_text)->toBeNull()
        ->and($first->fresh()->age_grading)->toBe('3+');
});
