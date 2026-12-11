<?php

use App\Ai\ProviderFiles;
use App\Enums\OrganizationRole;
use App\Enums\OrganizationType;
use App\Models\Brand;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\ProductCategory;
use App\Models\ProductTemplate;
use App\Models\SupplierConnection;
use App\Models\User;
use App\Support\OrganizationEntitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Laravel\Cashier\Subscription;
use Pest\Browser\Api\AwaitableWebpage;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\Browser\Support\BufferStreamedResponses;
use Tests\Browser\Support\IgnoreResizeObserverLoopNotices;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->afterEach(fn () => ApiRequestor::setHttpClient(null))
    ->in('Feature', 'Browser');

/**
 * The browser's benign "ResizeObserver loop" notice is not a page error,
 * and a file reaches the browser whole. See IgnoreResizeObserverLoopNotices
 * and BufferStreamedResponses for why.
 */
pest()->beforeEach(function () {
    app('router')->pushMiddlewareToGroup('web', IgnoreResizeObserverLoopNotices::class);
    app('router')->pushMiddlewareToGroup('web', BufferStreamedResponses::class);
})->in('Browser');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Create a user that belongs to a fresh organization with the given role,
 * with that organization already selected as their current one.
 *
 * @param  array<string, mixed>  $organizationAttributes
 * @return array{0: User, 1: Organization}
 */
function newOrganizationMember(OrganizationRole $role = OrganizationRole::Owner, array $organizationAttributes = []): array
{
    $user = User::factory()->withoutOrganization()->create();
    $organization = Organization::factory()->create($organizationAttributes);

    $organization->members()->attach($user, ['role' => $role->value]);
    $user->switchOrganization($organization);

    return [$user, $organization];
}

/**
 * Create a user that owns a supplier organization.
 *
 * @return array{0: User, 1: Organization}
 */
function newSupplierMember(OrganizationRole $role = OrganizationRole::Owner): array
{
    return newOrganizationMember($role, ['type' => OrganizationType::Supplier]);
}

/**
 * Create a distributor owner together with a supplier they can assign
 * products to. A supplier is required on every product, so every write test
 * needs one.
 *
 * @return array{0: User, 1: Organization, 2: SupplierConnection}
 */
function distributorWithSupplier(OrganizationRole $role = OrganizationRole::Owner): array
{
    [$user, $organization] = newOrganizationMember($role);

    return [$user, $organization, newSupplierConnection($organization)];
}

/**
 * Create a connection from the given distributor.
 *
 * Passing a supplier organization creates a connection that has already been
 * claimed and is live; leaving it out creates one still waiting to be claimed.
 *
 * @param  array<string, mixed>  $attributes
 */
function newSupplierConnection(Organization $distributor, ?Organization $supplier = null, array $attributes = []): SupplierConnection
{
    $factory = SupplierConnection::factory()->for($distributor, 'distributorOrganization');

    if ($supplier instanceof Organization) {
        $factory = $factory->active($supplier);
    }

    return $factory->create($attributes);
}

/**
 * Get one of the legal families an organization is created with.
 *
 * The list is per organization, so the lookup has to be too: every
 * distributor on the platform has a row called "Toy" and they are not
 * interchangeable.
 */
function legalFamily(Organization $organization, string $name = 'Toy'): ProductCategory
{
    return $organization->productCategories()->where('name', $name)->sole();
}

/**
 * Get a template under one of an organization's legal families, adding it
 * the first time it is asked for.
 *
 * Organizations start with the families but with no templates: what a
 * distributor holds a kind of product to is their own reading, so there is
 * nothing sensible to hand them. Every product names one all the same, so
 * every write test needs this.
 */
function familyTemplate(Organization $organization, string $family = 'Toy', string $name = 'Standard'): ProductTemplate
{
    return legalFamily($organization, $family)->templates()->firstOrCreate(['name' => $name]);
}

/**
 * Get a maker named under one trade, adding it the first time it is asked
 * for.
 *
 * A brand hangs off the supplier connection rather than off an
 * organization, so a test that wants to put one on a product needs the
 * trade that product sits on. Unlike the legal families nothing is created
 * with the organization, so it has to be named first.
 */
function carriedBrand(SupplierConnection $connection, string $name = 'Alpro'): Brand
{
    return $connection->brands()->firstOrCreate(['name' => $name]);
}

/**
 * Answer Stripe API calls without Stripe, recording each one.
 *
 * The answer comes from $respond, given the method and path; the client is
 * returned so a test can read what was sent from its `requests`. Every test
 * puts the real client back afterwards.
 *
 * @param  Closure(string, string): array<string, mixed>  $respond
 * @return object{requests: list<array{method: string, path: string, params: array<string, mixed>}>}
 */
function fakeStripe(Closure $respond): object
{
    config(['cashier.secret' => 'sk_test_fake']);

    $client = new class($respond) implements ClientInterface
    {
        /** @var list<array{method: string, path: string, params: array<string, mixed>}> */
        public array $requests = [];

        public function __construct(private Closure $respond) {}

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
        {
            $path = (string) parse_url($absUrl, PHP_URL_PATH);
            $this->requests[] = ['method' => strtoupper($method), 'path' => $path, 'params' => $params];

            return [json_encode(($this->respond)(strtoupper($method), $path)), 200, []];
        }
    };

    ApiRequestor::setHttpClient($client);

    return $client;
}

/**
 * Record a subscription the way Stripe's webhook would, without Stripe.
 *
 * @param  'monthly'|'yearly'  $interval
 */
function subscribeTo(Organization $organization, Plan $plan, string $interval = 'monthly', string $status = 'active'): Subscription
{
    $organization->forceFill(['stripe_id' => $organization->stripe_id ?? 'cus_'.Str::random(14)])->save();

    $price = (string) $plan->stripePriceFor($interval);

    $subscription = $organization->subscriptions()->create([
        'type' => OrganizationEntitlements::SUBSCRIPTION,
        'stripe_id' => 'sub_'.Str::random(14),
        'stripe_status' => $status,
        'stripe_price' => $price,
        'quantity' => 1,
    ]);

    $subscription->items()->create([
        'stripe_id' => 'si_'.Str::random(14),
        'stripe_product' => 'prod_'.Str::random(14),
        'stripe_price' => $price,
        'quantity' => 1,
    ]);

    return $subscription;
}

/**
 * Rewrite the page the way the browser's own translation does: every piece
 * of text is swapped for a `<font>` holding it, so the text nodes React
 * placed are no longer in the page. Whatever React does with them next is
 * what a reader using "Translate this page" runs into.
 */
function translateLikeTheBrowser(AwaitableWebpage $page): AwaitableWebpage
{
    $page->script(<<<'JS'
        () => {
            const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
            const texts = [];

            while (walker.nextNode()) {
                if (walker.currentNode.nodeValue.trim() !== '') {
                    texts.push(walker.currentNode);
                }
            }

            for (const text of texts) {
                const outer = document.createElement('font');
                const inner = document.createElement('font');

                inner.textContent = text.nodeValue;
                outer.appendChild(inner);
                text.replaceWith(outer);
            }
        }
        JS);

    return $page;
}

/**
 * A Kontor product row, as the API sends it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function kontorRow(array $overrides = []): array
{
    return [
        'Artnr' => 'gri04040',
        'Artean' => '4048565040402',
        'Herstellerid' => '038',
        'Hersteller' => 'Grimms',
        'Mpn' => '04040',
        'Bez1' => 'Steckfigur zwei Delphine',
        'Shoptitel' => 'Steckfigur zwei Delphine',
        'Kurztext' => 'Diese kleine handbemalte Steckfigur.',
        'Langtext' => '<p>Holz: Lindenholz handbemalt.</p><p>Masse: Höhe ca.7cm.</p>',
        'Ek' => 7.4,
        'UVP' => 7.4,
        'Ws_aktiv' => true,
        'MainImageURL' => 'gri04040.jpg',
        'ImageURL_1' => null,
        'ImageURL_2' => 'gri04040_2.JPG',
        ...$overrides,
    ];
}

/**
 * Kontor's envelope around some rows.
 *
 * @param  array<int, mixed>  $rows
 * @return array<string, mixed>
 */
function kontorEnvelope(array $rows, ?int $total = null): array
{
    return [
        'success' => true,
        'message' => 'OK',
        'meta' => ['rowCount' => count($rows), 'totalCount' => $total ?? count($rows)],
        'data' => $rows,
        'errorCode' => null,
    ];
}

/**
 * A real PDF that is one page-sized picture of noise, as a scan is.
 *
 * Stored uncompressed and at far more than screen resolution, so it is as
 * heavy as the scans suppliers send and Ghostscript has plenty to take off.
 * Noise, because it does not compress: the size is all in the pixels.
 */
function scannedPdf(int $pixels = 1200, float $inches = 2.0): string
{
    $points = (int) round($inches * 72);
    $content = "q {$points} 0 0 {$points} 0 0 cm /Scan Do Q";

    $objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 {$points} {$points}] /Resources << /XObject << /Scan 4 0 R >> >> /Contents 5 0 R >>",
        "<< /Type /XObject /Subtype /Image /Width {$pixels} /Height {$pixels} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Length ".($pixels * $pixels * 3)." >>\nstream\n".random_bytes($pixels * $pixels * 3)."\nendstream",
        '<< /Length '.strlen($content)." >>\nstream\n{$content}\nendstream",
    ];

    $pdf = "%PDF-1.4\n";
    $offsets = [];

    foreach ($objects as $index => $object) {
        $offsets[] = strlen($pdf);
        $pdf .= ($index + 1)." 0 obj\n{$object}\nendobj\n";
    }

    $xref = strlen($pdf);
    $pdf .= 'xref
0 '.(count($objects) + 1)."\n0000000000 65535 f \n";

    foreach ($offsets as $offset) {
        $pdf .= sprintf("%010d 00000 n \n", $offset);
    }

    return $pdf.'trailer
<< /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
}

/**
 * Stand in for Gemini's file API: uploads are named files/upload-1,
 * files/upload-2 and so on, and every stray request is refused.
 *
 * @param  array<int, string>  $states  what a file reports when asked, in turn; the last one repeats
 */
function fakeGeminiFiles(array $states = ['ACTIVE']): void
{
    /**
     * Faked once per test: Http keeps the first stub for a URL, so a test
     * asking for other states after its file's beforeEach only swaps them.
     */
    $alreadyFaked = app()->bound('testing.gemini-file-states');
    app()->instance('testing.gemini-file-states', $states);

    if ($alreadyFaked) {
        return;
    }

    $uploads = 0;
    $asked = 0;

    Sleep::fake();
    Http::preventStrayRequests();

    Http::fake([
        ProviderFiles::GEMINI_UPLOAD_URL => function () use (&$uploads) {
            $uploads++;

            return Http::response(['file' => ['name' => "files/upload-{$uploads}", 'state' => 'PROCESSING']]);
        },
        ProviderFiles::GEMINI_FILES_URL.'files/*' => function (Request $request) use (&$asked) {
            if ($request->method() === 'DELETE') {
                return Http::response([]);
            }

            $states = app('testing.gemini-file-states');

            return Http::response(['state' => $states[min($asked++, count($states) - 1)]]);
        },
    ]);
}

/**
 * Get the names of the files uploaded to the Gemini stand-in, in order.
 *
 * @return array<int, string>
 */
function geminiUploads(): array
{
    return Http::recorded(fn (Request $request): bool => $request->url() === ProviderFiles::GEMINI_UPLOAD_URL)
        ->map(fn (array $pair): ?string => collect($pair[0]->data())->first(fn (array $part): bool => isset($part['filename']))['filename'] ?? null)
        ->values()
        ->all();
}

/**
 * Get the Gemini files deleted from the stand-in, by name.
 *
 * @return array<int, string>
 */
function geminiDeletions(): array
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'DELETE')
        ->map(fn (array $pair): string => Str::after($pair[0]->url(), ProviderFiles::GEMINI_FILES_URL))
        ->values()
        ->all();
}
