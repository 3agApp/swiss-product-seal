<?php

use App\Enums\Locale;
use App\Enums\ProductDocumentType;
use App\Enums\ProductEventType;
use App\Enums\ProductReviewStatus;
use App\Enums\ProductSealStatus;
use App\Models\LabelBatch;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Product;
use App\Models\ProductDocument;
use App\Models\ProductFamily;
use App\Models\ProductTranslation;
use App\Models\ProductUnit;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * A distributor owner with a product that has papers, a translation, serials
 * and a settled review: everything a new version must or must not inherit.
 *
 * @return array{0: User, 1: Organization, 2: Product}
 */
function distributorWithTigerbox(): array
{
    [$user, $organization] = newOrganizationMember();

    $product = Product::factory()->for($organization)->create([
        'name' => 'Tigerbox Touch',
        'supplier_connection_id' => newSupplierConnection($organization)->id,
        'ean' => '7612345678900',
        'internal_article_number' => 'ART-4711',
        'supplier_article_number' => 'SUP-0815',
        'order_number' => 'PO-1',
        'warning_text' => 'Not suitable for children under 3 years.',
        'review_status' => ProductReviewStatus::Approved,
        'reviewed_at' => now(),
        'seal_override' => ProductSealStatus::Verified,
    ]);

    ProductTranslation::factory()->for($product)->create(['locale' => Locale::French]);
    ProductDocument::factory()->for($product)->ofType(ProductDocumentType::TestReport)->count(2)->create();
    ProductUnit::factory()->for(LabelBatch::factory()->for($product)->for($organization), 'batch')->for($product)->create();

    return [$user, $organization, $product];
}

/**
 * Ask for a new version of a product through the endpoint, naming the
 * version the product already is when it has no name yet, as the dialog
 * does.
 */
function addVersion(Organization $organization, Product $product, ?string $label = 'v2 (2025)', ?string $currentLabel = '2024 edition'): TestResponse
{
    return test()->post(route('products.versions.store', [
        'current_organization' => $organization->slug,
        'product' => $product->id,
    ]), array_filter(['version_label' => $label, 'current_version_label' => $currentLabel], fn (?string $value): bool => $value !== null));
}

test('a new version is a copy of the product with its own identifiers and the same papers', function () {
    [$user, $organization, $product] = distributorWithTigerbox();

    $this->actingAs($user);

    $response = addVersion($organization, $product);

    $version = Product::query()->whereKeyNot($product->id)->sole();

    $response->assertRedirect(route('products.edit', ['current_organization' => $organization->slug, 'product' => $version->id]));

    expect($version)
        ->name->toBe('Tigerbox Touch')
        ->version_label->toBe('v2 (2025)')
        ->warning_text->toBe('Not suitable for children under 3 years.')
        ->product_family_id->toBe($product->fresh()->product_family_id)
        ->product_family_id->not->toBeNull()
        ->uuid->not->toBe($product->uuid)
        ->ean->toBeNull()
        ->internal_article_number->toBeNull()
        ->supplier_article_number->toBeNull()
        ->order_number->toBeNull()
        ->review_status->toBe(ProductReviewStatus::Draft)
        ->reviewed_at->toBeNull()
        ->seal_override->toBeNull();

    expect($version->documents->modelKeys())->toEqualCanonicalizing($product->documents->modelKeys())
        ->and($version->translations->pluck('locale')->all())->toBe([Locale::French])
        ->and($version->units()->count())->toBe(0)
        ->and($version->labelBatches()->count())->toBe(0)
        ->and(ProductDocument::query()->count())->toBe(2);

    expect($product->fresh())
        ->version_label->toBe('2024 edition')
        ->review_status->toBe(ProductReviewStatus::Approved);

    expect($version->events()->pluck('type')->all())->toContain(ProductEventType::Created, ProductEventType::VersionCreated)
        ->and($product->events()->where('type', ProductEventType::VersionCreated)->value('note'))->toBe('Tigerbox Touch · v2 (2025)');
});

test('a third version joins the family the first two are in', function () {
    [$user, $organization, $product] = distributorWithTigerbox();

    $product->forceFill(['version_label' => '2024'])->save();

    $this->actingAs($user);

    addVersion($organization, $product, 'v2', currentLabel: null)->assertSessionHasNoErrors();
    $second = Product::query()->where('version_label', 'v2')->sole();

    addVersion($organization, $second, 'v3', currentLabel: null)->assertSessionHasNoErrors();

    expect($product->fresh()->version_label)->toBe('2024')
        ->and(Product::query()->distinct()->pluck('product_family_id')->all())->toBe([$product->fresh()->product_family_id]);
});

test('a new version needs a name', function () {
    [$user, $organization, $product] = distributorWithTigerbox();

    $this->actingAs($user);

    addVersion($organization, $product, '')
        ->assertSessionHasErrors(['version_label' => 'Give the new version a name, such as "v2" or "2025".']);

    expect(Product::query()->count())->toBe(1);
});

test('the first new version asks what the product already is called', function () {
    [$user, $organization, $product] = distributorWithTigerbox();

    $this->actingAs($user);

    addVersion($organization, $product, currentLabel: null)
        ->assertSessionHasErrors(['current_version_label' => 'Name the version this product is now, such as "v1" or "2024".']);

    expect(Product::query()->count())->toBe(1)
        ->and($product->fresh()->version_label)->toBeNull();
});

test('a version that already has a name keeps it, whatever is sent', function () {
    [$user, $organization, $product] = distributorWithTigerbox();

    $product->forceFill(['version_label' => 'Rev. C'])->save();

    $this->actingAs($user);

    addVersion($organization, $product, 'Rev. D', currentLabel: 'Something else')->assertSessionHasNoErrors();

    expect($product->fresh()->version_label)->toBe('Rev. C');
});

test('a new version cannot take a name another version already has', function (string $taken) {
    [$user, $organization, $product] = distributorWithTigerbox();

    $this->actingAs($user);

    addVersion($organization, $product, 'v2')->assertSessionHasNoErrors();
    $second = Product::query()->where('version_label', 'v2')->sole();

    addVersion($organization, $second, $taken, currentLabel: null)
        ->assertSessionHasErrors(['version_label' => 'Another version of this product already has this name.']);

    expect(Product::query()->count())->toBe(2);
})->with([
    'its own' => ['v2'],
    'a sibling, in other case and spacing' => [' 2024 EDITION '],
]);

test('the new version cannot share the name just given to the current one', function () {
    [$user, $organization, $product] = distributorWithTigerbox();

    $this->actingAs($user);

    addVersion($organization, $product, 'v1', currentLabel: 'V1')
        ->assertSessionHasErrors(['version_label' => 'Another version of this product already has this name.']);

    expect($product->fresh()->product_family_id)->toBeNull();
});

/**
 * Save a product through the edit form with a new version name and
 * everything else as it was.
 */
function renameVersion(Organization $organization, Product $product, ?string $label): TestResponse
{
    return test()->patch(route('products.update', [
        'current_organization' => $organization->slug,
        'product' => $product->id,
    ]), [
        ...$product->only(['name', 'product_category_id', 'product_template_id', 'supplier_connection_id']),
        'version_label' => $label,
    ]);
}

test('a version is renamed on its edit form', function () {
    [$user, $organization, $product] = distributorWithTigerbox();

    $this->actingAs($user);

    addVersion($organization, $product, 'v2')->assertSessionHasNoErrors();
    $second = Product::query()->where('version_label', 'v2')->sole();

    renameVersion($organization, $second, '2025 edition')->assertSessionHasNoErrors();

    expect($second->fresh()->version_label)->toBe('2025 edition');
});

test('a version cannot be renamed to another version\'s name', function () {
    [$user, $organization, $product] = distributorWithTigerbox();

    $this->actingAs($user);

    addVersion($organization, $product, 'v2')->assertSessionHasNoErrors();
    $second = Product::query()->where('version_label', 'v2')->sole();

    renameVersion($organization, $second, ' 2024 EDITION ')
        ->assertSessionHasErrors(['version_label' => 'Another version of this product already has this name.']);

    expect($second->fresh()->version_label)->toBe('v2');
});

test('a version cannot lose its name', function () {
    [$user, $organization, $product] = distributorWithTigerbox();

    $this->actingAs($user);

    addVersion($organization, $product, 'v2')->assertSessionHasNoErrors();
    $second = Product::query()->where('version_label', 'v2')->sole();

    renameVersion($organization, $second, '')
        ->assertSessionHasErrors(['version_label' => 'Give this version a name, so it can be told apart from the others.']);

    expect($second->fresh()->version_label)->toBe('v2');
});

test('a product without versions saves without a version name', function () {
    [$user, $organization, $product] = distributorWithTigerbox();

    $this->actingAs($user);

    renameVersion($organization, $product, null)->assertSessionHasNoErrors();

    expect($product->fresh()->version_label)->toBeNull();
});

test('a supplier cannot add a version of a product assigned to them', function () {
    [$supplierUser, $supplier] = newSupplierMember();
    [, $distributor] = newOrganizationMember();

    $product = Product::factory()->for($distributor)->create([
        'supplier_connection_id' => newSupplierConnection($distributor, $supplier)->id,
    ]);

    $this->actingAs($supplierUser);

    addVersion($supplier, $product)->assertForbidden();

    expect(Product::query()->count())->toBe(1);
});

test('a product of another organization cannot get a version', function () {
    [$user, $organization] = newOrganizationMember();
    $foreign = Product::factory()->create();

    $this->actingAs($user);

    addVersion($organization, $foreign)->assertNotFound();
});

test('the product page lists its versions and which papers it shares with them', function () {
    [$user, $organization, $product] = distributorWithTigerbox();

    $this->actingAs($user);

    addVersion($organization, $product);
    $version = Product::query()->whereKeyNot($product->id)->sole();

    $this->get(route('products.edit', ['current_organization' => $organization->slug, 'product' => $version->id]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('canAddVersion', true)
            ->has('versions', 2)
            ->where('versions.0.id', $product->id)
            ->where('versions.0.label', '2024 edition')
            ->where('versions.0.is_current', false)
            ->where('versions.1.id', $version->id)
            ->where('versions.1.is_current', true)
            ->where('product.version_label', 'v2 (2025)')
            ->where('product.documents.0.shared_with', [['id' => $product->id, 'label' => '2024 edition']]));
});

test('versions are listed in the order they are counted, not the order they were added', function () {
    [$user, $organization] = newOrganizationMember();
    $family = ProductFamily::factory()->create();

    $versions = collect(['7.4', '7.10', '7.0', '5', '6'])->mapWithKeys(fn (string $label): array => [
        $label => Product::factory()->for($organization)->create([
            'product_family_id' => $family->id,
            'version_label' => $label,
            'name' => 'Tigerbox Touch',
        ]),
    ]);

    $shared = ProductDocument::factory()->for($versions['7.4'])->ofType(ProductDocumentType::TestReport)->create(['is_public' => true]);
    $shared->products()->syncWithoutDetaching($versions->except('7.4')->pluck('id'));

    $this->actingAs($user)
        ->get(route('products.edit', ['current_organization' => $organization->slug, 'product' => $versions['7.4']->id]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('versions', fn ($listed) => collect($listed)->pluck('label')->all() === ['5', '6', '7.0', '7.4', '7.10'])
            ->where('product.documents.0.shared_with', fn ($listed) => collect($listed)->pluck('label')->all() === ['5', '6', '7.0', '7.10']));

    auth()->logout();

    $this->get(route('products.public', ['product' => $versions['7.4']->uuid]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('otherVersions', fn ($listed) => collect($listed)->pluck('label')->all() === ['5', '6', '7.0', '7.10']));
});

test('a product without versions lists none', function () {
    [$user, $organization, $product] = distributorWithTigerbox();

    $this->actingAs($user)
        ->get(route('products.edit', ['current_organization' => $organization->slug, 'product' => $product->id]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('versions', [])
            ->where('product.documents.0.shared_with', []));
});

test('a buyer reading one version sees its label and only its own papers', function () {
    [$user, $organization, $product] = distributorWithTigerbox();

    $this->actingAs($user);

    addVersion($organization, $product);
    $version = Product::query()->whereKeyNot($product->id)->sole();

    $shared = $product->documents->first();
    $shared->forceFill(['is_public' => true])->save();

    $onlyTheFirst = ProductDocument::factory()->for($product)->ofType(ProductDocumentType::TestReport)->create(['is_public' => true]);

    auth()->logout();

    $this->get(route('products.public', ['product' => $version->uuid]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('product.versionLabel', 'v2 (2025)')
            ->where('otherVersions', [['label' => '2024 edition', 'ean' => '7612345678900', 'url' => $product->publicUrl()]])
            ->where('documents', fn ($documents) => collect($documents)->pluck('id')->all() === [$shared->id]));

    $this->get(route('products.public', ['product' => $product->uuid]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('product.versionLabel', '2024 edition')
            ->has('documents', 2)
            ->where('otherVersions', [['label' => 'v2 (2025)', 'ean' => null, 'url' => $version->publicUrl()]]));
});

test('a new version counts against the plan\'s product limit', function () {
    [$user, $organization, $product] = distributorWithTigerbox();
    $organization->update(['billing_exempt' => false]);
    subscribeTo($organization, Plan::factory()->create(['max_products' => 1]));

    $this->actingAs($user);

    addVersion($organization, $product)->assertForbidden();

    expect($organization->products()->count())->toBe(1);

    $this->withoutExceptionHandling();

    expect(fn () => addVersion($organization, $product))
        ->toThrow(AuthorizationException::class, 'Your plan allows 1 product. Upgrade your plan to add more.');
});
