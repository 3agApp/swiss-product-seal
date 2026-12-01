<?php

use App\Actions\Products\CreateProductVersion;
use App\Enums\ProductDocumentType;
use App\Enums\ProductEventType;
use App\Enums\ProductRequirement;
use App\Enums\ProductReviewStatus;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductDocument;
use App\Models\ProductTemplate;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Storage::fake(ProductDocument::DISK);
});

/**
 * Two versions of one product, each with a file on the disk, the first
 * shared with the second.
 *
 * @return array{0: User, 1: Organization, 2: Product, 3: Product, 4: ProductDocument}
 */
function twoVersionsSharingADeclaration(): array
{
    [$user, $organization] = newOrganizationMember();

    $first = Product::factory()->for($organization)->create([
        'name' => 'Tigerbox Touch',
        'supplier_connection_id' => newSupplierConnection($organization)->id,
    ]);

    $declaration = ProductDocument::factory()->for($first)->ofType(ProductDocumentType::DeclarationOfConformity)->create(['name' => 'doc.pdf']);
    Storage::disk(ProductDocument::DISK)->put($declaration->path, 'pdf');

    $second = app(CreateProductVersion::class)->handle($first, 'v2', $user, $organization);

    return [$user, $organization, $first->fresh(), $second, $declaration];
}

/**
 * The route parameters for one of a version's papers.
 *
 * @return array{current_organization: string, product: int, document: int}
 */
function versionDocument(Organization $organization, Product $product, ProductDocument $document): array
{
    return ['current_organization' => $organization->slug, 'product' => $product->id, 'document' => $document->id];
}

test('a paper is shared with another version of the product', function () {
    [$user, $organization, $first] = twoVersionsSharingADeclaration();
    $second = app(CreateProductVersion::class)->handle($first, 'v3', $user, $organization);
    $manual = ProductDocument::factory()->for($first)->ofType(ProductDocumentType::ManualOrInstructions)->create();

    $this->actingAs($user)
        ->post(route('products.documents.links.store', versionDocument($organization, $first, $manual)), ['product_ids' => [$second->id]])
        ->assertSessionHasNoErrors();

    expect($second->documents()->pluck('product_documents.id')->all())->toContain($manual->id)
        ->and(ProductDocument::query()->count())->toBe(2)
        ->and($second->events()->where('type', ProductEventType::DocumentLinked)->exists())->toBeTrue();
});

test('a paper cannot be shared with a product that is not one of its versions', function () {
    [$user, $organization, $first, , $declaration] = twoVersionsSharingADeclaration();
    $unrelated = Product::factory()->for($organization)->create();

    $this->actingAs($user)
        ->post(route('products.documents.links.store', versionDocument($organization, $first, $declaration)), ['product_ids' => [$unrelated->id]])
        ->assertSessionHasErrors(['product_ids.0' => 'Documents can only be shared between versions of the same product.']);

    expect($unrelated->documents()->count())->toBe(0);
});

test('files are uploaded to several versions in one go', function () {
    [$user, $organization, $first, $second] = twoVersionsSharingADeclaration();

    $this->actingAs($user)
        ->post(route('products.documents.store', ['current_organization' => $organization->slug, 'product' => $first->id]), [
            'documents' => [['type' => 'test_report', 'file' => UploadedFile::fake()->create('en71.pdf', 10, 'application/pdf')]],
            'also_link_to' => [$second->id],
        ])
        ->assertSessionHasNoErrors();

    $report = ProductDocument::query()->where('name', 'en71.pdf')->sole();

    expect($report->products()->pluck('products.id')->all())->toEqualCanonicalizing([$first->id, $second->id])
        ->and($report->product_id)->toBe($first->id);
});

test('a paper taken off one version stays on the other, file and all', function () {
    [$user, $organization, $first, $second, $declaration] = twoVersionsSharingADeclaration();

    $this->actingAs($user)
        ->delete(route('products.documents.links.destroy', versionDocument($organization, $second, $declaration)))
        ->assertSessionHasNoErrors();

    expect($second->documents()->count())->toBe(0)
        ->and($first->documents()->pluck('product_documents.id')->all())->toBe([$declaration->id])
        ->and($second->events()->where('type', ProductEventType::DocumentUnlinked)->exists())->toBeTrue();

    Storage::disk(ProductDocument::DISK)->assertExists($declaration->path);
});

test('the last version holding a paper cannot just let go of it', function () {
    [$user, $organization, $first, $second, $declaration] = twoVersionsSharingADeclaration();
    $second->documents()->detach($declaration->id);

    $this->actingAs($user)
        ->delete(route('products.documents.links.destroy', versionDocument($organization, $first, $declaration)))
        ->assertSessionHasErrors(['document' => 'This is the only version holding the document. Delete it instead.']);

    expect($first->documents()->count())->toBe(1);
});

test('deleting a shared paper takes it off every version and records it on each', function () {
    [$user, $organization, $first, $second, $declaration] = twoVersionsSharingADeclaration();

    $this->actingAs($user)
        ->delete(route('products.documents.destroy', versionDocument($organization, $second, $declaration)))
        ->assertSessionHasNoErrors();

    $this->assertModelMissing($declaration);
    Storage::disk(ProductDocument::DISK)->assertMissing($declaration->path);

    foreach ([$first, $second] as $version) {
        expect($version->events()->where('type', ProductEventType::DocumentRemoved)->exists())->toBeTrue();
    }
});

test('a supplier changing a shared paper sends every version holding it back to draft', function () {
    [$supplierUser, $supplier] = newSupplierMember();
    [$owner, $distributor] = newOrganizationMember();

    $first = Product::factory()->for($distributor)->create([
        'supplier_connection_id' => newSupplierConnection($distributor, $supplier)->id,
    ]);
    $declaration = ProductDocument::factory()->for($first)->create();
    $second = app(CreateProductVersion::class)->handle($first, 'v2', $owner, $distributor);

    Product::query()->update(['review_status' => ProductReviewStatus::InReview]);

    $this->actingAs($supplierUser)
        ->patch(route('products.documents.update', versionDocument($supplier, $first, $declaration)), ['title' => 'EU declaration'])
        ->assertSessionHasNoErrors();

    expect($declaration->fresh()->title)->toBe('EU declaration');

    $this->actingAs($supplierUser)
        ->delete(route('products.documents.destroy', versionDocument($supplier, $first, $declaration)))
        ->assertSessionHasNoErrors();

    expect($first->fresh()->review_status)->toBe(ProductReviewStatus::Draft)
        ->and($second->fresh()->review_status)->toBe(ProductReviewStatus::Draft);
});

test('a shared paper is only changed by someone who may change every version holding it', function () {
    [$supplierUser, $supplier] = newSupplierMember();
    [$owner, $distributor] = newOrganizationMember();

    $first = Product::factory()->for($distributor)->create([
        'supplier_connection_id' => newSupplierConnection($distributor, $supplier)->id,
    ]);
    $declaration = ProductDocument::factory()->for($first)->create();
    $second = app(CreateProductVersion::class)->handle($first, 'v2', $owner, $distributor);

    $second->forceFill(['supplier_connection_id' => newSupplierConnection($distributor)->id])->save();

    $this->actingAs($supplierUser)
        ->delete(route('products.documents.destroy', versionDocument($supplier, $first, $declaration)))
        ->assertSessionHasErrors(['document' => 'This document is shared with a version you cannot change. Remove it from this version instead.']);

    $this->assertModelExists($declaration);

    $this->actingAs($supplierUser)
        ->delete(route('products.documents.links.destroy', versionDocument($supplier, $first, $declaration)))
        ->assertSessionHasNoErrors();

    expect($second->documents()->pluck('product_documents.id')->all())->toBe([$declaration->id])
        ->and($first->documents()->count())->toBe(0);
});

test('deleting a version keeps the papers another version still holds', function () {
    [$user, $organization, $first, $second, $declaration] = twoVersionsSharingADeclaration();

    $ownReport = ProductDocument::factory()->for($first)->create();
    Storage::disk(ProductDocument::DISK)->put($ownReport->path, 'pdf');

    $this->actingAs($user)
        ->delete(route('products.destroy', ['current_organization' => $organization->slug, 'product' => $first->id]))
        ->assertRedirect();

    $this->assertModelMissing($ownReport);
    Storage::disk(ProductDocument::DISK)->assertMissing($ownReport->path);

    expect($second->documents()->pluck('product_documents.id')->all())->toBe([$declaration->id])
        ->and($declaration->fresh()->product_id)->toBeNull();
    Storage::disk(ProductDocument::DISK)->assertExists($declaration->path);
});

test('a shared paper answers the requirement on every version holding it', function () {
    [$user, $organization] = newOrganizationMember();

    $template = ProductTemplate::factory()->create([
        'product_category_id' => legalFamily($organization)->id,
        ProductRequirement::DeclarationOfConformity->value => true,
    ]);

    $first = Product::factory()->for($organization)->usingTemplate($template)->create();
    ProductDocument::factory()->for($first)->ofType(ProductDocumentType::DeclarationOfConformity)->create();
    $second = app(CreateProductVersion::class)->handle($first, 'v2', $user, $organization);

    $missing = Product::query()->missingRequirement(ProductRequirement::DeclarationOfConformity)->count();

    expect($missing)->toBe(0)
        ->and($second->load(['template', 'documents'])->completeness()->score)->toBe(100);
});

test('a version only lists the other versions holding a paper that the viewer may open', function () {
    [$supplierUser, $supplier] = newSupplierMember();
    [$owner, $distributor] = newOrganizationMember();

    $first = Product::factory()->for($distributor)->create([
        'supplier_connection_id' => newSupplierConnection($distributor, $supplier)->id,
    ]);
    ProductDocument::factory()->for($first)->create();
    $second = app(CreateProductVersion::class)->handle($first, 'Other supplier edition', $owner, $distributor);

    $second->forceFill(['supplier_connection_id' => newSupplierConnection($distributor)->id])->save();

    $this->actingAs($supplierUser)
        ->get(route('products.edit', ['current_organization' => $supplier->slug, 'product' => $first->id]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('versions', 1)
            ->where('product.documents.0.shared_with', [])
            ->where('product.documents.0.is_shared', true));
});

test('showing every product image records it on each version holding a shared one', function () {
    [$user, $organization] = newOrganizationMember();

    $first = Product::factory()->for($organization)->create([
        'supplier_connection_id' => newSupplierConnection($organization)->id,
    ]);
    ProductDocument::factory()->for($first)->ofType(ProductDocumentType::ProductImage)->create([
        'name' => 'front.png',
        'mime_type' => 'image/png',
        'is_public' => false,
    ]);
    $second = app(CreateProductVersion::class)->handle($first, 'v2', $user, $organization);

    $this->actingAs($user)
        ->patch(route('products.images.visibility', ['current_organization' => $organization->slug, 'product' => $second->id]), ['is_public' => true])
        ->assertSessionHasNoErrors();

    foreach ([$first, $second] as $version) {
        expect($version->events()->where('type', ProductEventType::DocumentPublished)->value('note'))->toBe('front.png');
    }
});

test('rolling the sharing back hands a paper to a version that still holds it', function () {
    [, , $first, $second, $declaration] = twoVersionsSharingADeclaration();

    $first->documents()->detach($declaration->id);
    $declaration->forceFill(['product_id' => null])->save();

    $migration = require database_path('migrations/2026_12_01_041358_share_product_documents_between_products.php');

    $migration->down();

    expect(DB::table('product_documents')->where('id', $declaration->id)->value('product_id'))->toBe($second->id);
    Storage::disk(ProductDocument::DISK)->assertExists($declaration->path);

    /**
     * Put the schema back for the tests that follow. Its backfill is not
     * asserted here: inside the test's transaction SQLite cannot switch off
     * foreign keys, so rebuilding the documents table cascades into the
     * links it has just written.
     */
    $migration->up();
});
