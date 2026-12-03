<?php

use App\Actions\Products\CreateProductVersion;
use App\Enums\ProductDocumentType;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductDocument;
use App\Models\ProductFamily;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake(ProductDocument::DISK);
});

/**
 * A distributor owner with a product holding one declaration of conformity.
 *
 * @return array{0: User, 1: Organization, 2: Product, 3: ProductDocument}
 */
function tigerboxWithDeclaration(): array
{
    [$user, $organization] = newOrganizationMember();

    $product = Product::factory()->for($organization)->create([
        'name' => 'Tigerbox Touch',
        'supplier_connection_id' => newSupplierConnection($organization)->id,
    ]);

    $declaration = ProductDocument::factory()->for($product)->ofType(ProductDocumentType::DeclarationOfConformity)->create([
        'name' => 'declaration.pdf',
        'uploaded_by' => $user->id,
    ]);

    return [$user, $organization, $product, $declaration];
}

test('a distributor adds a version and lands on it with both versions listed', function () {
    [$user, $organization, $product] = tigerboxWithDeclaration();

    $this->actingAs($user);

    visit(route('products.edit', ['current_organization' => $organization->slug, 'product' => $product->id]))
        ->click('@add-product-version')
        ->type('@current-version-label', '2024 edition')
        ->type('@version-label', 'v2 (2025)')
        ->click('@create-version')
        ->assertSeeIn('@product-versions', '2024 edition')
        ->assertSeeIn('@product-versions', 'v2 (2025)')
        ->assertValue('@product-version-label', 'v2 (2025)')
        ->assertNoJavaScriptErrors();

    $version = Product::query()->where('version_label', 'v2 (2025)')->sole();

    expect($version->documents()->pluck('product_documents.name')->all())->toBe(['declaration.pdf'])
        ->and($product->fresh()->version_label)->toBe('2024 edition');
});

test('adding a version to a product that already has a name only asks for the new one', function () {
    [$user, $organization, $product] = tigerboxWithDeclaration();
    $product->forceFill(['version_label' => 'Rev. C'])->save();

    $this->actingAs($user);

    visit(route('products.edit', ['current_organization' => $organization->slug, 'product' => $product->id]))
        ->click('@add-product-version')
        ->assertMissing('@current-version-label')
        ->type('@version-label', 'Rev. D')
        ->click('@create-version')
        ->assertSeeIn('@product-versions', 'Rev. C')
        ->assertSeeIn('@product-versions', 'Rev. D')
        ->assertNoJavaScriptErrors();
});

test('a shared document is taken off one version and stays on the other', function () {
    [$user, $organization, $product, $declaration] = tigerboxWithDeclaration();
    $version = app(CreateProductVersion::class)->handle($product, 'v2', $user, $organization);

    $this->actingAs($user);

    visit(route('products.edit', ['current_organization' => $organization->slug, 'product' => $version->id, 'tab' => 'documents']))
        ->assertSeeIn('@product-document-shared-with', 'Shared with Version 1')
        ->click('@product-document-delete-button')
        ->assertSeeIn('@delete-document-shared-with', 'Version 1')
        ->click('@unlink-document-confirm')
        ->assertSee('Document removed from this version.')
        ->assertMissing('@product-document-row')
        ->assertNoJavaScriptErrors();

    expect($version->documents()->count())->toBe(0)
        ->and($product->documents()->pluck('product_documents.id')->all())->toBe([$declaration->id]);
});

test('a document is shared with another version from its row', function () {
    [$user, $organization, $product, $declaration] = tigerboxWithDeclaration();
    $version = app(CreateProductVersion::class)->handle($product, 'v2', $user, $organization);
    $version->documents()->detach($declaration->id);

    $this->actingAs($user);

    visit(route('products.edit', ['current_organization' => $organization->slug, 'product' => $product->id, 'tab' => 'documents']))
        ->click('@product-document-share-button')
        ->click("@share-document-version-{$version->id}")
        ->click('@share-document-confirm')
        ->assertSeeIn('@product-document-shared-with', 'Shared with v2')
        ->assertNoJavaScriptErrors();

    expect($version->documents()->pluck('product_documents.id')->all())->toBe([$declaration->id]);
});

test('a buyer on one version\'s page finds the other versions by their barcode', function () {
    [$user, $organization, $product] = tigerboxWithDeclaration();
    $product->forceFill(['version_label' => '2024', 'ean' => '7612345678900'])->save();

    $version = app(CreateProductVersion::class)->handle($product, '2025', $user, $organization);
    $version->forceFill(['ean' => '7612345678917'])->save();

    visit($product->publicUrl())
        ->assertSeeIn('@product-version', '2024')
        ->assertSeeIn('@product-other-versions', 'Check that the EAN on your packaging matches the one above.')
        ->assertSeeIn('@product-other-version', '2025')
        ->assertSeeIn('@product-other-version', '7612345678917')
        ->click('@product-other-version')
        ->assertSeeIn('@product-version', '2025')
        ->assertSeeIn('@product-ean', '7612345678917')
        ->assertNoJavaScriptErrors();
});

test('the version switcher counts up from the oldest version, whatever order they were added in', function () {
    [$user, $organization] = newOrganizationMember();
    $family = ProductFamily::factory()->create();

    $current = collect(['7.4', '7.10', '7.0', '5', '6'])
        ->map(fn (string $label): Product => Product::factory()->for($organization)->create([
            'product_family_id' => $family->id,
            'version_label' => $label,
            'name' => 'Tigerbox Touch',
        ]))
        ->first();

    $this->actingAs($user);

    $page = visit(route('products.edit', ['current_organization' => $organization->slug, 'product' => $current->id]))
        ->assertSeeIn('@product-versions', '7.10')
        ->assertNoJavaScriptErrors();

    expect($page->script('[...document.querySelectorAll(\'[data-test="product-versions"] [data-test^="product-version-"]\')].map((pill) => pill.innerText.trim())'))
        ->toBe(['5', '6', '7.0', '7.4', '7.10']);
});
