<?php

use App\Actions\Products\CreateProductVersion;
use App\Models\LabelBatch;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\ProductUnitCheck;
use App\Models\ProductUnitReport;
use App\Models\User;
use App\Notifications\Products\UnitReported;
use App\Support\Turnstile;
use App\Support\UnitDevice;
use App\Support\UnitNetwork;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * One packet of a product, off a run of one.
 */
function aPacket(array $attributes = []): ProductUnit
{
    [, $organization] = newOrganizationMember();

    $product = Product::factory()->for($organization)->create([
        'name' => 'Magnetic Building Set',
        'supplier_connection_id' => newSupplierConnection($organization)->id,
    ]);

    return ProductUnit::factory()
        ->for(LabelBatch::factory()->for($product)->for($organization), 'batch')
        ->for($product)
        ->create($attributes);
}

beforeEach(function () {
    /** Inertia's server-side rendering, when a dev server runs, is the only other request let through. */
    Http::preventStrayRequests()->allowStrayRequests(['*/__inertia_ssr']);
    config(['services.turnstile.hostnames' => ['swiss-product-seal.ch']]);
});

/**
 * Have Cloudflare's Siteverify answer every token with the given body,
 * by default a pass for the check form on our own site.
 *
 * @param  array<string, mixed>  $answer
 */
function cloudflareAnswers(array $answer = []): void
{
    Http::fake([Turnstile::VERIFY_URL => Http::response([
        'success' => true,
        'action' => Turnstile::UNIT_CHECK_ACTION,
        'hostname' => 'swiss-product-seal.ch',
        'error-codes' => [],
        ...$answer,
    ])]);
}

/**
 * A browser, as the cookie it carries and the hash it is stored as.
 *
 * @return array{0: string, 1: string}
 */
function aBrowser(): array
{
    $id = (string) Str::uuid();

    return [$id, hash_hmac('sha256', $id, (string) config('app.key'))];
}

/**
 * Check a packet's serial from a browser, with Turnstile passed.
 */
function checkPacket(ProductUnit $unit, ?string $browser = null, ?string $serial = null, ?Product $on = null, string $ip = '203.0.113.10'): TestResponse
{
    cloudflareAnswers();
    $test = test()->withServerVariables(['REMOTE_ADDR' => $ip]);

    if ($browser !== null) {
        $test = $test->withCookie(UnitDevice::COOKIE, $browser);
    }

    return $test->post(
        route('products.public.check', ['product' => ($on ?? $unit->product)->uuid]),
        ['serial' => $serial ?? $unit->formattedSerial(), Turnstile::RESPONSE_FIELD => 'a-token'],
    );
}

test('scanning a label fills the serial in and says nothing about the packet', function () {
    $unit = aPacket();

    $this->get($unit->url())
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('products/public')
            ->where('product.name', 'Magnetic Building Set')
            ->where('serial', $unit->formattedSerial())
            ->where('checkResult', null)
            ->where('checkable', true)
            ->where('checkUrl', route('products.public.check', ['product' => $unit->product->uuid])));

    expect($unit->checks()->count())->toBe(0)
        ->and($unit->fresh()->first_checked_at)->toBeNull();
});

test('a serial off the label is filled in however it was written', function () {
    $unit = aPacket(['serial' => '0123ABCD4567']);

    $this->get(route('products.public.unit', ['product' => $unit->product->uuid, 'serial' => 'o123abcd4567']))
        ->assertInertia(fn (Assert $page) => $page->where('serial', '0123-ABCD-4567'));
});

test('the first check of a new packet says it is genuine and first', function () {
    $unit = aPacket();
    [$browser] = aBrowser();

    checkPacket($unit, $browser)->assertRedirect($unit->url());

    $this->withCookie(UnitDevice::COOKIE, $browser)
        ->get($unit->url())
        ->assertInertia(fn (Assert $page) => $page
            ->where('checkResult.status', 'first_check')
            ->where('checkResult.serial', $unit->formattedSerial())
            ->where('checkResult.earlierChecks', 0)
            ->where('checkResult.history', []));

    expect($unit->checks()->count())->toBe(1)
        ->and($unit->fresh()->first_checked_at)->not->toBeNull();
});

test('the result is shown once, to whoever checked, and not to a later visit', function () {
    $unit = aPacket();

    checkPacket($unit);

    $this->get($unit->url())->assertInertia(fn (Assert $page) => $page->where('checkResult.status', 'first_check'));
    $this->get($unit->url())->assertInertia(fn (Assert $page) => $page->where('checkResult', null));
});

test('checking again from the same device is still genuine, with its own history', function () {
    [$browser, $hash] = aBrowser();
    $unit = ProductUnit::factory()->checkedBy($hash, now()->subDays(2))->create(['label_batch_id' => aPacket()->label_batch_id]);

    checkPacket($unit, $browser);

    $this->get($unit->url())
        ->assertInertia(fn (Assert $page) => $page
            ->where('checkResult.status', 'checked_before')
            ->where('checkResult.earlierChecks', 1)
            ->where('checkResult.history.0.thisDevice', true));
});

test('a code checked from another device warns, and shows when it was checked', function () {
    [, $owner] = aBrowser();
    [$someoneElse] = aBrowser();
    $checkedAt = now()->subDays(3)->startOfSecond();

    $unit = ProductUnit::factory()->checkedBy($owner, $checkedAt)->create(['label_batch_id' => aPacket()->label_batch_id]);

    checkPacket($unit, $someoneElse);

    $this->get($unit->url())
        ->assertInertia(fn (Assert $page) => $page
            ->where('checkResult.status', 'checked_elsewhere')
            ->where('checkResult.earlierChecks', 1)
            ->where('checkResult.history.0.at', $checkedAt->toIso8601String())
            ->where('checkResult.history.0.thisDevice', false));

    expect($unit->checks()->count())->toBe(2);
});

test('the history is newest first and capped, with the total kept', function () {
    $unit = aPacket();

    /**
     * Read once: a second on the clock passing between the setup and the
     * assertion would otherwise fail the test on a slow runner.
     */
    $start = now()->startOfSecond();

    foreach (range(1, ProductUnit::HISTORY_LENGTH + 5) as $earlier) {
        $unit->checks()->create(['device_hash' => str_pad((string) $earlier, 64, '0')])
            ->forceFill(['created_at' => $start->copy()->subHours(100 - $earlier)])->save();
    }

    checkPacket($unit);

    $this->get($unit->url())
        ->assertInertia(fn (Assert $page) => $page
            ->where('checkResult.earlierChecks', ProductUnit::HISTORY_LENGTH + 5)
            ->has('checkResult.history', ProductUnit::HISTORY_LENGTH)
            ->where('checkResult.history.0.at', $start->copy()->subHours(100 - ProductUnit::HISTORY_LENGTH - 5)->toIso8601String()));
});

test('a serial nobody issued is reported as not recognised, and nothing is recorded', function () {
    $unit = aPacket();

    $this->from($unit->product->publicUrl());

    checkPacket($unit, serial: 'ZZZZ-ZZZZ-ZZZZ')->assertRedirect($unit->product->publicUrl());

    $this->get($unit->product->publicUrl())
        ->assertInertia(fn (Assert $page) => $page
            ->where('checkResult.status', 'unknown')
            ->where('checkResult.serial', 'ZZZZ-ZZZZ-ZZZZ'));

    expect($unit->checks()->count())->toBe(0);
});

test('a serial issued for another product is not recognised on this one', function () {
    $unit = aPacket();
    $other = aPacket();

    checkPacket($unit, on: $other->product);

    $this->get($other->product->publicUrl())
        ->assertInertia(fn (Assert $page) => $page->where('checkResult.status', 'unknown'));

    expect($unit->checks()->count())->toBe(0);
});

test('a code from another version of the product is genuine, and leads to that version\'s page', function () {
    $unit = aPacket();
    $owner = User::factory()->create();
    $first = $unit->product;
    $first->forceFill(['version_label' => '2025'])->save();

    $earlier = app(CreateProductVersion::class)->handle($first, '2024', $owner, $first->organization);

    $this->from($earlier->publicUrl());

    checkPacket($unit, on: $earlier)->assertRedirect($unit->url());

    $this->get($first->publicUrl())
        ->assertInertia(fn (Assert $page) => $page
            ->where('checkResult.status', 'first_check')
            ->where('checkResult.otherVersion', '2025'));

    $this->get($earlier->publicUrl())
        ->assertInertia(fn (Assert $page) => $page->where('checkResult', null));

    expect($unit->checks()->count())->toBe(1);
});

test('a code checked on its own version\'s page carries no note about another version', function () {
    $unit = aPacket();

    checkPacket($unit);

    $this->get($unit->product->publicUrl())
        ->assertInertia(fn (Assert $page) => $page->where('checkResult.otherVersion', null));
});

test('a version without serials of its own still offers a check, for the codes of its other versions', function () {
    $unit = aPacket();
    $version = app(CreateProductVersion::class)->handle($unit->product, 'v2', User::factory()->create(), $unit->product->organization);

    $this->get($version->publicUrl())
        ->assertInertia(fn (Assert $page) => $page->where('checkable', true));
});

test('the report mail names the version of the packet', function () {
    $unit = aPacket();
    $unit->product->forceFill(['version_label' => 'Rev. C'])->save();
    $check = $unit->checks()->create(['device_hash' => str_repeat('a', 64)]);
    $report = $unit->reports()->create(['product_unit_check_id' => $check->id]);

    $mail = (new UnitReported($report, $unit->load('product.organization', 'batch')))->toMail($unit->product->organization);

    expect($mail->subject)->toContain('Magnetic Building Set · Rev. C');
});

test('a result is only ever shown on the page of the product it was checked on', function () {
    $unit = aPacket();
    $other = aPacket();

    checkPacket($unit);

    $this->get($other->product->publicUrl())
        ->assertInertia(fn (Assert $page) => $page->where('checkResult', null));
});

test('a withdrawn code says so, and the check is not kept', function () {
    $unit = aPacket(['revoked_at' => now()]);

    checkPacket($unit);

    $this->get($unit->url())
        ->assertInertia(fn (Assert $page) => $page
            ->where('checkResult.status', 'revoked')
            ->where('checkResult.history', []));

    expect($unit->checks()->count())->toBe(0);
});

test('checking asks Cloudflare first, and a token it turns down checks nothing', function () {
    $unit = aPacket();
    cloudflareAnswers(['success' => false, 'error-codes' => ['invalid-input-response']]);

    $this->post(route('products.public.check', ['product' => $unit->product->uuid]), ['serial' => $unit->formattedSerial(), Turnstile::RESPONSE_FIELD => 'a-token'])
        ->assertSessionHasErrors(['turnstile' => 'We could not confirm you are a person. Wait for the security check to finish, then press Check again.']);

    Http::assertSent(fn (Request $request) => $request->url() === Turnstile::VERIFY_URL
        && $request['secret'] === config('services.turnstile.secret_key')
        && $request['response'] === 'a-token'
        && $request['remoteip'] === '127.0.0.1');

    expect($unit->checks()->count())->toBe(0);
});

test('a check without a token is turned away without asking Cloudflare', function () {
    $unit = aPacket();
    cloudflareAnswers();

    $this->post(route('products.public.check', ['product' => $unit->product->uuid]), ['serial' => $unit->formattedSerial()])
        ->assertSessionHasErrors('turnstile');

    Http::assertNothingSent();
    expect($unit->checks()->count())->toBe(0);
});

test('a token Cloudflare passed for another action or another site checks nothing', function (array $answer) {
    $unit = aPacket();
    cloudflareAnswers($answer);

    $this->post(route('products.public.check', ['product' => $unit->product->uuid]), ['serial' => $unit->formattedSerial(), Turnstile::RESPONSE_FIELD => 'a-token'])
        ->assertSessionHasErrors('turnstile');

    expect($unit->checks()->count())->toBe(0);
})->with([
    'another action' => [['action' => 'login']],
    'another site' => [['hostname' => 'counterfeit.example']],
]);

test('Cloudflare\'s testing keys pass without an action or a hostname', function () {
    $unit = aPacket();

    Http::fake([Turnstile::VERIFY_URL => Http::response([
        'success' => true,
        'hostname' => 'example.com',
        'error-codes' => [],
        'metadata' => ['result_with_testing_key' => true],
    ])]);

    $this->post(route('products.public.check', ['product' => $unit->product->uuid]), ['serial' => $unit->formattedSerial(), Turnstile::RESPONSE_FIELD => 'a-token'])
        ->assertSessionHasNoErrors();

    expect($unit->checks()->count())->toBe(1);
});

test('nothing is checked while Cloudflare cannot be reached', function () {
    $unit = aPacket();
    Http::fake([Turnstile::VERIFY_URL => Http::failedConnection()]);

    $this->post(route('products.public.check', ['product' => $unit->product->uuid]), ['serial' => $unit->formattedSerial(), Turnstile::RESPONSE_FIELD => 'a-token'])
        ->assertSessionHasErrors('turnstile');

    expect($unit->checks()->count())->toBe(0);
});

test('nothing is checked while no secret is set, and Cloudflare is not asked', function () {
    $unit = aPacket();
    config(['services.turnstile.secret_key' => null]);
    cloudflareAnswers();

    $this->post(route('products.public.check', ['product' => $unit->product->uuid]), ['serial' => $unit->formattedSerial(), Turnstile::RESPONSE_FIELD => 'a-token'])
        ->assertSessionHasErrors('turnstile');

    Http::assertNothingSent();
    expect($unit->checks()->count())->toBe(0);
});

test('the page hands the widget its site key', function () {
    $unit = aPacket();
    config(['services.turnstile.site_key' => '1x00000000000000000000AA']);

    $this->get($unit->url())
        ->assertInertia(fn (Assert $page) => $page->where('turnstileSiteKey', '1x00000000000000000000AA'));
});

test('a serial has to be typed', function () {
    $unit = aPacket();

    $this->post(route('products.public.check', ['product' => $unit->product->uuid]), ['serial' => ''])
        ->assertSessionHasErrors(['serial' => 'Enter the serial printed beside the QR code.']);
});

test('the packet page says nothing more about the trade than the plain page', function () {
    $unit = aPacket();

    $this->get($unit->url())
        ->assertInertia(fn (Assert $page) => $page
            ->missing('product.supplier_connection_id')
            ->missing('product.documents')
            ->missing('unit'));
});

test('serials cannot be tried faster than a person types', function () {
    $unit = aPacket();
    $check = route('products.public.check', ['product' => $unit->product->uuid]);

    foreach (range(1, 30) as $attempt) {
        $this->post($check, ['serial' => 'ZZZZ-ZZZZ-ZZZZ']);
    }

    $this->post($check, ['serial' => $unit->serial])->assertTooManyRequests();
});

test('the plain page offers a check only for a product whose packets carry serials', function () {
    $unit = aPacket();
    $plain = Product::factory()->for($unit->product->organization)->create(['supplier_connection_id' => $unit->product->supplier_connection_id]);

    $this->get($unit->product->publicUrl())
        ->assertInertia(fn (Assert $page) => $page->where('checkable', true)->where('serial', null));

    $this->get($plain->publicUrl())
        ->assertInertia(fn (Assert $page) => $page->where('checkable', false));
});

test('the reader\'s language is read off the switch\'s cookie, and the server answers in it', function () {
    $unit = aPacket();

    $this->withUnencryptedCookie('public_lang', 'de')
        ->get($unit->url())
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'de'));

    $this->withUnencryptedCookie('public_lang', 'de')
        ->post(route('products.public.check', ['product' => $unit->product->uuid]), ['serial' => $unit->formattedSerial()])
        ->assertSessionHasErrors(['turnstile' => 'Wir konnten nicht bestätigen, dass Sie ein Mensch sind. Warten Sie, bis die Sicherheitsprüfung abgeschlossen ist, und drücken Sie dann erneut auf Prüfen.']);

    $this->withUnencryptedCookie('public_lang', 'it')
        ->get($unit->url())
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'it'));

    $this->withUnencryptedCookie('public_lang', 'xx')
        ->get($unit->url())
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'en'));
});

test('a check keeps a hash of its network, never the address', function () {
    $unit = aPacket();
    [$browser] = aBrowser();

    checkPacket($unit, $browser, ip: '198.51.100.23');

    $check = $unit->checks()->sole();

    expect($check->network_hash)->toHaveLength(64)
        ->and($check->network_hash)->not->toContain('198.51.100')
        ->and($check->network_hash)->toBe(hash_hmac('sha256', 'unit-network|198.51.100.0/24', (string) config('app.key')));
});

test('a network is the address\'s prefix', function (string $ip, ?string $prefix) {
    expect(UnitNetwork::prefix($ip))->toBe($prefix);
})->with([
    'IPv4 keeps its first three parts' => ['198.51.100.23', '198.51.100.0/24'],
    'IPv6 keeps its first 48 bits' => ['2001:db8:abcd:12::1', '20010db8abcd::/48'],
    'IPv4 written as IPv6 is still IPv4' => ['::ffff:198.51.100.23', '198.51.100.0/24'],
    'nonsense has none' => ['not-an-ip', null],
]);

test('each earlier check says whether it came from this device and this network', function () {
    $unit = aPacket();
    [$me] = aBrowser();
    [$partner] = aBrowser();

    checkPacket($unit, $me, ip: '198.51.100.10');           // same device, other network
    checkPacket($unit, $partner, ip: '203.0.113.20');       // other device, same network
    checkPacket($unit, $partner, ip: '192.0.2.30');         // other device, other network
    checkPacket($unit, $me, ip: '203.0.113.40');            // same device, same network

    checkPacket($unit, $me, ip: '203.0.113.99');

    $this->get($unit->url())
        ->assertInertia(fn (Assert $page) => $page
            ->where('checkResult.status', 'checked_elsewhere')
            ->where('checkResult.history.0.thisDevice', true)
            ->where('checkResult.history.0.thisNetwork', true)
            ->where('checkResult.history.1.thisDevice', false)
            ->where('checkResult.history.1.thisNetwork', false)
            ->where('checkResult.history.2.thisDevice', false)
            ->where('checkResult.history.2.thisNetwork', true)
            ->where('checkResult.history.3.thisDevice', true)
            ->where('checkResult.history.3.thisNetwork', false)
            /** The partner's phone is the one other device; the two networks that are not the reader's are numbered by first appearance. */
            ->where('checkResult.history.0.device', null)
            ->where('checkResult.history.0.network', null)
            ->where('checkResult.history.1.device', 1)
            ->where('checkResult.history.1.network', 2)
            ->where('checkResult.history.2.device', 1)
            ->where('checkResult.history.2.network', null)
            ->where('checkResult.history.3.device', null)
            ->where('checkResult.history.3.network', 1));
});

test('other devices are numbered in the order they first checked, so one stranger reads apart from many', function () {
    $unit = aPacket();
    [$first] = aBrowser();
    [$second] = aBrowser();
    [$reader] = aBrowser();

    checkPacket($unit, $first, ip: '198.51.100.1');
    checkPacket($unit, $second, ip: '192.0.2.1');
    checkPacket($unit, $first, ip: '198.51.100.2');

    checkPacket($unit, $reader, ip: '203.0.113.1');

    $this->get($unit->url())
        ->assertInertia(fn (Assert $page) => $page
            ->where('checkResult.history.0.device', 1)
            ->where('checkResult.history.0.network', 1)
            ->where('checkResult.history.1.device', 2)
            ->where('checkResult.history.1.network', 2)
            ->where('checkResult.history.2.device', 1)
            ->where('checkResult.history.2.network', 1));
});

test('a check from before networks were kept says nothing about its network', function () {
    [$owner] = aBrowser();
    [$someoneElse] = aBrowser();

    $unit = ProductUnit::factory()->checkedBy(hash_hmac('sha256', $owner, (string) config('app.key')))->create(['label_batch_id' => aPacket()->label_batch_id]);

    checkPacket($unit, $someoneElse);

    $this->get($unit->url())
        ->assertInertia(fn (Assert $page) => $page
            ->where('checkResult.history.0.thisNetwork', null));
});

/**
 * Report the packet the browser just checked.
 *
 * @param  array<string, mixed>  $data
 */
function reportPacket(ProductUnit $unit, array $data = [], ?Product $on = null): TestResponse
{
    return test()->post(route('products.public.report', ['product' => ($on ?? $unit->product)->uuid]), $data);
}

test('a buyer told the code was checked elsewhere can report it, and the distributor hears', function () {
    Notification::fake();

    [$user, $organization] = newOrganizationMember();
    $product = Product::factory()->for($organization)->create(['supplier_connection_id' => newSupplierConnection($organization)->id]);
    $unit = ProductUnit::factory()
        ->for(LabelBatch::factory()->for($product)->for($organization), 'batch')
        ->for($product)
        ->checkedBy(str_repeat('a', 64))
        ->create();
    [$buyer] = aBrowser();

    checkPacket($unit, $buyer);

    $this->get($unit->url())
        ->assertInertia(fn (Assert $page) => $page->where('checkResult.reportable', true));

    reportPacket($unit, ['message' => 'Bought it sealed at a market stall.', 'contact_email' => 'buyer@example.com'])
        ->assertRedirect($unit->url());

    $report = ProductUnitReport::query()->sole();

    expect($report->product_unit_id)->toBe($unit->id)
        ->and($report->check->id)->toBe(ProductUnitCheck::query()->latest('id')->value('id'))
        ->and($report->message)->toBe('Bought it sealed at a market stall.')
        ->and($report->contact_email)->toBe('buyer@example.com');

    Notification::assertSentTo($user, UnitReported::class, fn (UnitReported $notification) => $notification->report->is($report));

    $this->get($unit->url())
        ->assertInertia(fn (Assert $page) => $page
            ->where('reportSent', true)
            ->where('checkResult.status', 'checked_elsewhere')
            ->where('checkResult.reportable', false));
});

test('the report mail names the serial and the run, and keeps the buyer\'s words plain', function () {
    $unit = aPacket();
    $check = $unit->checks()->create(['device_hash' => str_repeat('a', 64)]);
    $report = $unit->reports()->create(['product_unit_check_id' => $check->id, 'message' => '[click](https://evil.example)', 'contact_email' => 'buyer@example.com']);

    $mail = (new UnitReported($report, $unit->load('product.organization', 'batch')))->toMail($unit->product->organization);
    $lines = implode("\n", $mail->introLines);

    expect($mail->subject)->toContain($unit->formattedSerial())
        ->and($lines)->toContain($unit->batch->issued_for)
        ->and($lines)->toContain('\\[click\\]\\(https://evil\\.example\\)')
        ->and($lines)->toContain('buyer@example.com')
        ->and($mail->actionUrl)->toContain('/label-batches/'.$unit->label_batch_id);
});

test('a report needs a check this browser just made that was checked elsewhere', function () {
    Notification::fake();
    $unit = aPacket();
    [$buyer] = aBrowser();

    reportPacket($unit)->assertSessionHasErrors('report');

    checkPacket($unit, $buyer);
    expect($unit->checks()->count())->toBe(1);

    reportPacket($unit)->assertSessionHasErrors('report');

    expect(ProductUnitReport::query()->count())->toBe(0);
    Notification::assertNothingSent();
});

test('a check can be reported once, and only on its own product', function () {
    Notification::fake();
    $unit = ProductUnit::factory()->checkedBy(str_repeat('a', 64))->create(['label_batch_id' => aPacket()->label_batch_id]);
    $unit->update(['product_id' => $unit->batch->product_id]);
    $unit->refresh();
    $other = Product::factory()->for($unit->product->organization)->create(['supplier_connection_id' => $unit->product->supplier_connection_id]);
    [$buyer] = aBrowser();

    checkPacket($unit, $buyer);

    reportPacket($unit, on: $other)->assertSessionHasErrors('report');
    reportPacket($unit)->assertRedirect($unit->url());
    reportPacket($unit)->assertSessionHasErrors('report');

    expect(ProductUnitReport::query()->count())->toBe(1);
});

test('a report\'s message and address are checked', function () {
    $unit = ProductUnit::factory()->checkedBy(str_repeat('a', 64))->create(['label_batch_id' => aPacket()->label_batch_id]);
    $unit->update(['product_id' => $unit->batch->product_id]);
    [$buyer] = aBrowser();

    checkPacket($unit->refresh(), $buyer);

    reportPacket($unit, ['message' => str_repeat('x', 1001), 'contact_email' => 'not-an-address'])
        ->assertSessionHasErrors(['message', 'contact_email']);

    $this->get($unit->url())
        ->assertInertia(fn (Assert $page) => $page->where('checkResult.reportable', true));

    expect(ProductUnitReport::query()->count())->toBe(0);
});

/**
 * A serial of a distributor with one member, checked once from some other device.
 *
 * @return array{0: ProductUnit, 1: User}
 */
function aPacketCheckedElsewhere(): array
{
    [$user, $organization] = newOrganizationMember();
    $product = Product::factory()->for($organization)->create(['supplier_connection_id' => newSupplierConnection($organization)->id]);

    $unit = ProductUnit::factory()
        ->for(LabelBatch::factory()->for($product)->for($organization), 'batch')
        ->for($product)
        ->checkedBy(str_repeat('a', 64))
        ->create();

    return [$unit, $user];
}

test('a device reports a packet once, however often it checks it again', function () {
    Notification::fake();
    [$unit, $user] = aPacketCheckedElsewhere();
    [$buyer] = aBrowser();

    checkPacket($unit, $buyer);
    reportPacket($unit)->assertRedirect($unit->url());

    checkPacket($unit, $buyer);

    $this->get($unit->url())
        ->assertInertia(fn (Assert $page) => $page
            ->where('checkResult.status', 'checked_elsewhere')
            ->where('checkResult.reportable', false));

    reportPacket($unit)->assertSessionHasErrors('report');

    expect($unit->reports()->count())->toBe(1);
    Notification::assertSentToTimes($user, UnitReported::class, 1);
});

test('a second buyer\'s report the same day is kept, without another mail', function () {
    Notification::fake();
    [$unit, $user] = aPacketCheckedElsewhere();
    [$first] = aBrowser();
    [$second] = aBrowser();

    checkPacket($unit, $first);
    reportPacket($unit)->assertRedirect($unit->url());

    checkPacket($unit, $second);
    reportPacket($unit)->assertRedirect($unit->url());

    expect($unit->reports()->count())->toBe(2);
    Notification::assertSentToTimes($user, UnitReported::class, 1);

    $this->travel(25)->hours();
    [$third] = aBrowser();

    checkPacket($unit, $third);
    reportPacket($unit)->assertRedirect($unit->url());

    Notification::assertSentToTimes($user, UnitReported::class, 2);
});

test('a contact address that could carry a link is turned away', function (string $address) {
    [$unit] = aPacketCheckedElsewhere();
    [$buyer] = aBrowser();

    checkPacket($unit, $buyer);

    reportPacket($unit, ['contact_email' => $address])->assertSessionHasErrors('contact_email');

    expect($unit->reports()->count())->toBe(0);
})->with([
    'a quoted Markdown link' => ['"[click](https://evil.example)"@example.com'],
    'a quoted tag' => ['"<b>hi</b>"@example.com'],
]);

test('two sends of the same report racing each other leave one report and no error page', function () {
    Notification::fake();
    [$unit] = aPacketCheckedElsewhere();
    [$buyer] = aBrowser();

    checkPacket($unit, $buyer);
    $check = $unit->checks()->reorder('id', 'desc')->first();

    /** The other send wins the insert just after this one looked. */
    ProductUnitReport::creating(function () use ($unit, $check) {
        DB::table('product_unit_reports')->insert(['product_unit_id' => $unit->id, 'product_unit_check_id' => $check->id, 'created_at' => now()]);
    });

    reportPacket($unit)->assertSessionHasErrors('report');

    expect($unit->reports()->count())->toBe(1);
    Notification::assertNothingSent();
});
