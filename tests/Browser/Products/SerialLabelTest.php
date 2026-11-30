<?php

use App\Models\LabelBatch;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\ProductUnitReport;
use App\Support\Turnstile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

/**
 * The widget is Cloudflare's own, drawn with its always-passing test key;
 * what Siteverify answers is faked here.
 */
beforeEach(fn () => config([
    'services.turnstile.site_key' => '1x00000000000000000000AA',
    'services.turnstile.hostnames' => ['swiss-product-seal.ch'],
]));

/**
 * Have Siteverify pass each token for the check form, or turn it down.
 */
function siteverifyAnswers(bool ...$passes): void
{
    $sequence = Http::sequence();

    foreach ($passes as $pass) {
        $sequence->push([
            'success' => $pass,
            'action' => Turnstile::UNIT_CHECK_ACTION,
            'hostname' => 'swiss-product-seal.ch',
            'error-codes' => $pass ? [] : ['invalid-input-response'],
        ]);
    }

    Http::fake([Turnstile::VERIFY_URL => $sequence]);
}

/**
 * A packet off a run of one.
 */
function aPacketToScan(): ProductUnit
{
    [, $organization] = newOrganizationMember();

    $product = Product::factory()->for($organization)->create([
        'name' => 'Magnetic Building Set',
        'supplier_connection_id' => newSupplierConnection($organization)->id,
    ]);

    return ProductUnit::factory()
        ->for(LabelBatch::factory()->for($product)->for($organization), 'batch')
        ->for($product)
        ->create();
}

test('a buyer scans a label, passes Turnstile and checks the packet', function () {
    $unit = aPacketToScan();
    siteverifyAnswers(false, true);

    visit($unit->url())
        ->assertValue('@check-serial', $unit->formattedSerial())
        ->assertMissing('@check-result')
        ->click('@check-submit')
        ->assertSee('We could not confirm you are a person.')
        ->assertMissing('@check-result')
        /** The widget hands out a fresh token, as the first one is spent. */
        ->click('@check-submit')
        ->assertSee('Genuine product')
        ->assertSee('this is the first time anyone has checked it')
        ->assertNoJavaScriptErrors();

    expect($unit->checks()->count())->toBe(1);
});

test('a buyer checking a code someone else checked sees the warning and the history', function () {
    $unit = aPacketToScan();
    $unit->check(str_repeat('a', 64));
    siteverifyAnswers(true);

    visit($unit->url())
        ->click('@check-submit')
        ->assertSee('Checked before')
        ->assertSee('1 earlier check')
        ->assertSee('Device 1')
        ->assertPresent('@check-history-entry')
        ->assertSeeIn('@check-history-entry', ', GMT')
        ->assertNoJavaScriptErrors();
});

test('a buyer sees which earlier checks shared their network, and reports a check that was not theirs', function () {
    Notification::fake();
    $unit = aPacketToScan();
    /** The browser test reaches the app from 127.0.0.1: the first check shares its network, the second does not. */
    $unit->check(str_repeat('a', 64), hash_hmac('sha256', 'unit-network|127.0.0.0/24', (string) config('app.key')));
    $unit->check(str_repeat('b', 64), str_repeat('f', 64));
    siteverifyAnswers(true);

    visit($unit->url())
        ->click('@check-submit')
        ->assertSee('Checked before')
        ->assertSee('Same network')
        ->assertSee('Network 1')
        ->assertSee('Device 1')
        ->assertSee('Device 2')
        ->assertPresent('@check-network-hint')
        ->click('@report-open')
        ->fill('@report-message', 'Bought it sealed yesterday')
        ->fill('@report-email', 'buyer@example.com')
        ->click('@report-submit')
        ->assertPresent('@report-sent')
        ->assertSee('Your report was sent')
        ->assertSee('Checked before')
        ->assertMissing('@report-open')
        ->assertNoJavaScriptErrors();

    expect(ProductUnitReport::query()->sole())
        ->message->toBe('Bought it sealed yesterday')
        ->contact_email->toBe('buyer@example.com');
});

test('an answer kept from before devices were numbered still names the other device in words', function () {
    $unit = aPacketToScan();

    /** What check() stored in the session before the numbers existed. */
    $this->withSession(['unit_check_result' => [
        'product' => $unit->product->uuid,
        'serial' => $unit->formattedSerial(),
        'status' => 'checked_elsewhere',
        'checkedAt' => now()->toIso8601String(),
        'earlierChecks' => 1,
        'history' => [['at' => now()->subDay()->toIso8601String(), 'thisDevice' => false, 'thisNetwork' => false]],
        'reportable' => false,
    ]]);

    visit($unit->url())
        ->assertSee('Checked before')
        ->assertSeeIn('@check-history-device', 'Another device')
        ->assertSeeIn('@check-history-network', 'Other network')
        ->assertDontSee('Device ?')
        ->assertNoJavaScriptErrors();
});

test('the public page switches language, and the server answers in that language too', function (string $locale, string $title, string $refusal) {
    $unit = aPacketToScan();
    siteverifyAnswers(false);

    visit($unit->url())
        ->select('@public-locale-toggle', $locale)
        ->assertSee($title)
        ->click('@check-submit')
        ->assertSee($refusal)
        ->assertNoJavaScriptErrors();
})->with([
    'German' => ['de', 'Ist dieses Produkt echt?', 'Wir konnten nicht bestätigen, dass Sie ein Mensch sind.'],
    'French' => ['fr', 'Ce produit est-il authentique ?', "Nous n'avons pas pu confirmer que vous êtes une personne."],
    'Italian' => ['it', 'Questo prodotto è originale?', 'Non è stato possibile confermare che Lei sia una persona.'],
]);

test('a serial typed on the check page leads to its packet, and an unknown one is warned about', function () {
    $unit = aPacketToScan();

    visit(route('check'))
        ->fill('@check-serial', 'ZZZZ-ZZZZ-ZZZZ')
        ->click('@check-submit')
        ->assertSee('This code is not registered. The product may not be genuine.')
        ->fill('@check-serial', strtolower($unit->formattedSerial()))
        ->click('@check-submit')
        ->assertSee('Magnetic Building Set')
        ->assertValue('@check-serial', $unit->formattedSerial())
        ->assertNoJavaScriptErrors();
});

test('a distributor issues a run of labels and withdraws it', function () {
    [$user, $organization] = newOrganizationMember();

    $product = Product::factory()->for($organization)->create([
        'name' => 'Magnetic Building Set',
        'supplier_connection_id' => newSupplierConnection($organization)->id,
    ]);

    $this->actingAs($user);

    visit(route('products.edit', ['current_organization' => $organization->slug, 'product' => $product->id, 'tab' => 'public']))
        ->assertSee('Serialised labels')
        ->assertMissing('@product-qr-panel')
        ->fill('@label-quantity', '12')
        ->click('@label-issue')
        ->assertSee('Say who or what these labels are for')
        ->fill('@label-issued-for', 'Spielwaren Muster AG')
        ->fill('@label-quantity', '12')
        ->click('@label-issue')
        ->assertSee('Spielwaren Muster AG')
        /** Answered with a redirect to the plain address, the tab stays put. */
        ->assertAriaAttribute('@product-tab-public', 'selected', 'true')
        ->assertQueryStringHas('tab', 'public')
        ->assertSee('12 boxes')
        ->assertSee('0 / 12 checked')
        ->click('@label-batch-pdf')
        ->assertPresent('@label-print-frame')
        ->click('@label-batch-withdraw')
        ->click('@label-batch-withdraw-confirm')
        ->assertMissing('@label-batch-pdf')
        ->assertNoJavaScriptErrors();

    expect($product->units()->count())->toBe(12)
        ->and($product->units()->whereNull('revoked_at')->count())->toBe(0);
});

test('the run overview shows unusual serials first and filters between them', function () {
    [$user, $organization] = newOrganizationMember();

    $product = Product::factory()->for($organization)->create([
        'name' => 'Magnetic Building Set',
        'supplier_connection_id' => newSupplierConnection($organization)->id,
    ]);

    $batch = LabelBatch::issue($product, 5, 'Spielwaren Muster AG', null, $user, $organization);
    $copied = $batch->units()->first();

    foreach (range(1, config('labels.unusual_checks')) as $time) {
        $copied->check(str_pad((string) $time, 64, 'd'));
    }

    $this->actingAs($user);

    visit(route('products.edit', ['current_organization' => $organization->slug, 'product' => $product->id, 'tab' => 'public']))
        ->assertSee('1 unusual')
        ->click('@label-batch-overview')
        ->assertSee('Labels for Spielwaren Muster AG')
        ->assertPresent('@label-batch-unusual-warning')
        ->assertCount('@label-unit-row', 1)
        ->assertSeeIn('@label-unit-row', $copied->formattedSerial())
        ->click('@label-filter-all')
        ->assertCount('@label-unit-row', 5)
        ->assertNoJavaScriptErrors();
});

test('the run overview opens on what buyers reported, with their words', function () {
    [$user, $organization] = newOrganizationMember();

    $product = Product::factory()->for($organization)->create([
        'name' => 'Magnetic Building Set',
        'supplier_connection_id' => newSupplierConnection($organization)->id,
    ]);

    $batch = LabelBatch::issue($product, 3, 'Spielwaren Muster AG', null, $user, $organization);
    $reported = $batch->units()->first();
    $reported->check(str_repeat('a', 64), str_repeat('1', 64));
    $last = $reported->check(str_repeat('b', 64), str_repeat('2', 64));
    $reported->reports()->create(['product_unit_check_id' => $last['checkId'], 'message' => 'Never opened before', 'contact_email' => 'buyer@example.com']);

    $this->actingAs($user);

    visit(route('products.label-batches.show', ['current_organization' => $organization->slug, 'product' => $product->id, 'label_batch' => $batch->id]))
        ->assertSeeIn('@label-batch-reported-count', '1')
        ->assertCount('@label-unit-row', 1)
        ->assertSeeIn('@label-unit-row', $reported->formattedSerial())
        ->assertSeeIn('@label-unit-reports', 'Reported by 1 buyer')
        ->assertSeeIn('@label-unit-report', 'Never opened before')
        ->assertSeeIn('@label-unit-report', 'buyer@example.com')
        ->click('@label-filter-all')
        ->assertCount('@label-unit-row', 3)
        ->assertNoJavaScriptErrors();
});
