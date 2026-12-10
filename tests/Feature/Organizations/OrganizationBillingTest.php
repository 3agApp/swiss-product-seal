<?php

use App\Actions\Organizations\StartPlanCheckout;
use App\Enums\OrganizationRole;
use App\Enums\OrganizationType;
use App\Enums\PlanLimit;
use App\Models\LabelBatch;
use App\Models\Organization;
use App\Models\OrganizationInvitation;
use App\Models\Plan;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Stripe\Exception\InvalidRequestException;

beforeEach(function () {
    Notification::fake();
});

/**
 * An owner of a distributor that plans apply to: no exemption and no grace.
 *
 * @param  array<string, mixed>  $attributes
 * @return array{0: User, 1: Organization}
 */
function billableDistributor(OrganizationRole $role = OrganizationRole::Owner, array $attributes = []): array
{
    return newOrganizationMember($role, [...Organization::factory()->billable()->raw(), ...$attributes]);
}

test('a distributor without a plan after its grace period is read-only', function () {
    [$owner, $organization] = billableDistributor();

    $response = Gate::forUser($owner)->inspect('create', [Product::class, $organization]);

    expect($organization->entitlements()->isReadOnly())->toBeTrue()
        ->and($response->denied())->toBeTrue()
        ->and($response->message())->toBe('Choose a plan to add to your organization again.')
        ->and($organization->entitlements()->banner())->toBe(['state' => 'read_only', 'graceEndsAt' => null]);
});

test('a distributor has no limits while exempt or in its grace period', function (array $attributes, ?string $bannerState) {
    [$owner, $organization] = billableDistributor(attributes: $attributes);

    expect($organization->entitlements()->isReadOnly())->toBeFalse()
        ->and(Gate::forUser($owner)->allows('create', [Product::class, $organization]))->toBeTrue()
        ->and($organization->entitlements()->banner()['state'] ?? null)->toBe($bannerState);
})->with([
    'exempt' => [['billing_exempt' => true], null],
    'grace period' => [['billing_grace_ends_at' => now()->addDays(3)], 'grace'],
]);

test('a plan bought during the grace period applies its limits at once', function () {
    [$owner, $organization] = billableDistributor(attributes: ['billing_grace_ends_at' => now()->addDays(3)]);
    Product::factory()->for($organization)->count(2)->create();
    subscribeTo($organization, Plan::factory()->create(['max_products' => 2]));

    expect($organization->entitlements()->limitFor(PlanLimit::Products))->toBe(2)
        ->and(Gate::forUser($owner)->allows('create', [Product::class, $organization]))->toBeFalse()
        ->and($organization->entitlements()->banner())->toBeNull();
});

test('a plan caps the serialised labels issued in a month, and says how many are left', function () {
    [$owner, $organization] = billableDistributor();
    subscribeTo($organization, Plan::factory()->create(['max_serial_labels_per_month' => 30]));
    $product = Product::factory()->for($organization)->create();
    $issue = fn (int $quantity) => $this->actingAs($owner)->post(
        route('products.label-batches.store', ['current_organization' => $organization->slug, 'product' => $product->id]),
        ['quantity' => $quantity, 'issued_for' => 'Spielwaren Muster AG'],
    );

    $issue(25)->assertSessionHasNoErrors();
    $issue(10)->assertSessionHasErrors(['quantity' => 'Your plan has 5 serialised labels left this month.']);
    $issue(5)->assertSessionHasNoErrors();
    $issue(1)->assertSessionHasErrors(['quantity' => 'Your plan allows 30 serialised labels a month. Upgrade your plan to issue more.']);

    expect(LabelBatch::sum('quantity'))->toBe(30)
        ->and($organization->entitlements()->summary()['limitMessages']['serial_labels'])
        ->toBe('Your plan allows 30 serialised labels a month. Upgrade your plan to issue more.');
});

test('the serialised label allowance starts again each month', function () {
    [$owner, $organization] = billableDistributor();
    subscribeTo($organization, Plan::factory()->create(['max_serial_labels_per_month' => 10]));
    $product = Product::factory()->for($organization)->create();

    $this->travelTo(now()->startOfMonth()->addDays(3));
    LabelBatch::issue($product, 10, 'September run', null, $owner, $organization);

    expect($organization->entitlements()->allows(PlanLimit::SerialLabels))->toBeFalse();

    $this->travelTo(now()->addMonthNoOverflow()->startOfMonth());

    expect($organization->entitlements()->allows(PlanLimit::SerialLabels, 10))->toBeTrue();
});

test('a supplier is never limited', function () {
    [$owner, $organization] = newOrganizationMember(organizationAttributes: [
        ...Organization::factory()->billable()->raw(),
        'type' => OrganizationType::Supplier,
    ]);

    expect($organization->entitlements()->isReadOnly())->toBeFalse()
        ->and($organization->entitlements()->allows(PlanLimit::Members, 50))->toBeTrue()
        ->and($organization->entitlements()->summary())->toBeNull();
});

test('the subscribed plan caps the products, whichever interval is paid', function (string $interval) {
    [$owner, $organization] = billableDistributor();
    subscribeTo($organization, Plan::factory()->create(['max_products' => 2]), $interval);

    Product::factory()->for($organization)->create();

    expect(Gate::forUser($owner)->allows('create', [Product::class, $organization]))->toBeTrue();

    Product::factory()->for($organization)->create();

    $response = Gate::forUser($owner)->inspect('create', [Product::class, $organization]);

    expect($response->denied())->toBeTrue()
        ->and($response->message())->toBe('Your plan allows 2 products. Upgrade your plan to add more.');
})->with(['monthly', 'yearly']);

test('an unpaid subscription does not count, a cancelled one counts until it ends', function (array $attributes, bool $readOnly) {
    [, $organization] = billableDistributor();
    subscribeTo($organization, Plan::factory()->unlimited()->create())->update($attributes);

    expect($organization->fresh()->entitlements()->isReadOnly())->toBe($readOnly);
})->with([
    'incomplete' => [['stripe_status' => 'incomplete'], true],
    'past due' => [['stripe_status' => 'past_due'], true],
    'cancelled, still running' => [['ends_at' => now()->addWeek()], false],
    'cancelled and ended' => [['ends_at' => now()->subDay()], true],
]);

test('the dashboard hides new products and says why once the plan is full', function () {
    [$owner, $organization] = billableDistributor();
    subscribeTo($organization, Plan::factory()->create(['max_products' => 1]));
    Product::factory()->for($organization)->create();

    $this->actingAs($owner)
        ->get(route('dashboard', ['current_organization' => $organization->slug]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('canCreateProduct', false)
            ->where('billing.banner', null)
            ->where('billing.limitMessages.products', 'Your plan allows 1 product. Upgrade your plan to add more.')
            ->where('billing.limitMessages.members', null)
            ->where('billing.canView', true)
            ->where('billing.canManage', true));
});

test('invitations stop at the plan\'s member limit, counting the ones still open', function () {
    [$owner, $organization] = billableDistributor();
    subscribeTo($organization, Plan::factory()->create(['max_members' => 2]));

    OrganizationInvitation::factory()->for($organization)->create();

    $this->actingAs($owner)
        ->post(route('organizations.invitations.store', $organization), [
            'email' => 'third@example.com',
            'role' => OrganizationRole::Member->value,
        ])
        ->assertForbidden();

    $this->get(route('organizations.edit', $organization))
        ->assertInertia(fn (Assert $page) => $page
            ->where('memberLimit', 'Your plan allows 2 team members. Upgrade your plan to add more.')
            ->where('canViewBilling', true));
});

test('at the member limit an open invitation can be resent but an expired one cannot', function () {
    [$owner, $organization] = billableDistributor();
    subscribeTo($organization, Plan::factory()->create(['max_members' => 2]));

    $open = OrganizationInvitation::factory()->for($organization)->create();

    $this->actingAs($owner)
        ->post(route('organizations.invitations.resend', [$organization, $open]))
        ->assertRedirect();

    $open->update(['expires_at' => now()->subDay()]);
    OrganizationInvitation::factory()->for($organization)->create();

    $this->post(route('organizations.invitations.resend', [$organization, $open]))
        ->assertForbidden();
});

test('an invitation cannot be accepted once the plan has no room for it', function () {
    [$owner, $organization] = billableDistributor();
    $plan = Plan::factory()->create(['max_members' => 2]);
    subscribeTo($organization, $plan);

    $invitee = User::factory()->create();
    $invitation = OrganizationInvitation::factory()->for($organization)->create(['email' => $invitee->email]);

    $plan->update(['max_members' => 1]);

    $this->actingAs($invitee)
        ->post(route('invitations.accept', $invitation))
        ->assertRedirect(route('invitations.index'));

    expect($organization->members()->whereKey($invitee->id)->exists())->toBeFalse()
        ->and($invitation->fresh()->accepted_at)->toBeNull();

    $plan->update(['max_members' => 2]);

    $this->post(route('invitations.accept', $invitation))
        ->assertRedirect(route('dashboard'));

    expect($organization->members()->whereKey($invitee->id)->exists())->toBeTrue();
});

test('the owner sees the plans on offer and what the organization uses', function () {
    [$owner, $organization] = billableDistributor();
    $starter = Plan::factory()->create(['name' => 'Starter', 'max_products' => 10, 'max_members' => 3, 'sort_order' => 1]);
    Plan::factory()->unlimited()->create(['name' => 'Business', 'sort_order' => 2]);
    Plan::factory()->create(['name' => 'Retired', 'is_active' => false]);
    subscribeTo($organization, $starter, 'yearly');
    Product::factory()->for($organization)->count(4)->create();

    $this->actingAs($owner)
        ->get(route('organizations.billing.show', $organization))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('organizations/billing')
            ->where('standing', 'subscribed')
            ->where('currentPlanName', 'Starter')
            ->where('subscription.interval', 'yearly')
            ->where('canManage', true)
            ->where('plans.0.name', 'Starter')
            ->where('plans.0.isCurrent', true)
            ->where('plans.1.name', 'Business')
            ->where('plans.1.limits.0.max', null)
            ->has('plans', 2)
            ->where('usage.0', ['key' => 'products', 'label' => 'Products', 'used' => 4, 'max' => 10])
            ->where('usage.1', ['key' => 'members', 'label' => 'Team members', 'used' => 1, 'max' => 3]));
});

test('an admin sees the plan but only the owner may change it', function () {
    [$admin, $organization] = billableDistributor(OrganizationRole::Admin);
    $plan = Plan::factory()->create();

    $this->actingAs($admin)
        ->get(route('organizations.billing.show', $organization))
        ->assertInertia(fn (Assert $page) => $page->where('canManage', false));

    $this->post(route('organizations.billing.checkout', $organization), ['plan' => $plan->id, 'interval' => 'monthly'])
        ->assertForbidden();

    $this->get(route('organizations.billing.portal', $organization))
        ->assertForbidden();
});

test('billing is for the people who run an approved distributor', function (OrganizationRole $role, array $attributes) {
    [$user, $organization] = billableDistributor($role, $attributes);

    $this->actingAs($user)
        ->get(route('organizations.billing.show', $organization))
        ->assertForbidden();
})->with([
    'a plain member' => [OrganizationRole::Member, []],
    'a supplier' => [OrganizationRole::Owner, ['type' => OrganizationType::Supplier]],
    'a distributor waiting on review' => [OrganizationRole::Owner, ['status' => 'submitted']],
]);

test('choosing a plan sends the owner to Stripe Checkout', function () {
    [$owner, $organization] = billableDistributor();
    $plan = Plan::factory()->create();

    $this->mock(StartPlanCheckout::class)
        ->shouldReceive('handle')
        ->once()
        ->withArgs(fn (Organization $for, Plan $chosen, string $interval, string $returnUrl) => $for->is($organization)
            && $chosen->is($plan)
            && $interval === 'yearly'
            && $returnUrl === route('organizations.billing.show', $organization))
        ->andReturn('https://checkout.stripe.com/c/pay/cs_test_123');

    $this->actingAs($owner)
        ->post(route('organizations.billing.checkout', $organization), ['plan' => $plan->id, 'interval' => 'yearly'], ['X-Inertia' => 'true'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', 'https://checkout.stripe.com/c/pay/cs_test_123');
});

test('a plan no longer on offer cannot be chosen', function () {
    [$owner, $organization] = billableDistributor();
    $retired = Plan::factory()->create(['is_active' => false]);

    $this->mock(StartPlanCheckout::class)->shouldNotReceive('handle');

    $this->actingAs($owner)
        ->post(route('organizations.billing.checkout', $organization), ['plan' => $retired->id, 'interval' => 'monthly'])
        ->assertSessionHasErrors('plan');
});

test('an organization that already pays is not sent to Checkout again', function () {
    [$owner, $organization] = billableDistributor();
    $plan = Plan::factory()->create();
    subscribeTo($organization, $plan);

    $this->mock(StartPlanCheckout::class)->shouldNotReceive('handle');

    $this->actingAs($owner)
        ->from(route('organizations.billing.show', $organization))
        ->post(route('organizations.billing.checkout', $organization), ['plan' => $plan->id, 'interval' => 'monthly'])
        ->assertRedirect(route('organizations.billing.show', $organization));
});

test('a plan sold only monthly cannot be bought yearly', function () {
    [, $organization] = billableDistributor();
    $plan = Plan::factory()->create(['stripe_yearly_price_id' => null]);

    app(StartPlanCheckout::class)->handle($organization, $plan, 'yearly', 'https://example.test/billing');
})->throws(ValidationException::class);

test('the billing portal needs a Stripe customer to open', function () {
    [$owner, $organization] = billableDistributor();

    $this->actingAs($owner)
        ->get(route('organizations.billing.portal', $organization))
        ->assertNotFound();
});

test('a distributor still applying can invite a colleague to help', function () {
    [$owner, $organization] = billableDistributor(attributes: ['status' => 'draft']);

    $this->actingAs($owner)
        ->post(route('organizations.invitations.store', $organization), [
            'email' => 'colleague@example.com',
            'role' => OrganizationRole::Admin->value,
        ])
        ->assertRedirect(route('organizations.edit', $organization));

    expect($organization->invitations()->where('email', 'colleague@example.com')->exists())->toBeTrue();
});

test('plan limits are only explained to those whose role could add more', function () {
    [$member, $organization] = billableDistributor(OrganizationRole::Member);

    $this->actingAs($member)
        ->get(route('dashboard', ['current_organization' => $organization->slug]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('billing.banner.state', 'read_only')
            ->where('billing.limitMessages.products', null)
            ->where('billing.limitMessages.members', null));
});

test('an unpaid subscription has to be settled before another is started', function () {
    [$owner, $organization] = billableDistributor();
    $plan = Plan::factory()->create();
    subscribeTo($organization, $plan, status: 'incomplete');

    $this->mock(StartPlanCheckout::class)->shouldNotReceive('handle');

    $this->actingAs($owner)
        ->from(route('organizations.billing.show', $organization))
        ->post(route('organizations.billing.checkout', $organization), ['plan' => $plan->id, 'interval' => 'monthly'])
        ->assertRedirect(route('organizations.billing.show', $organization));
});

test('the owner is told when Stripe cannot open the payment page', function () {
    [$owner, $organization] = billableDistributor();
    $plan = Plan::factory()->create();

    $this->mock(StartPlanCheckout::class)
        ->shouldReceive('handle')
        ->andThrow(InvalidRequestException::factory('No such price'));

    $this->actingAs($owner)
        ->from(route('organizations.billing.show', $organization))
        ->post(route('organizations.billing.checkout', $organization), ['plan' => $plan->id, 'interval' => 'monthly'])
        ->assertRedirect(route('organizations.billing.show', $organization))
        ->assertInertiaFlash('toast', ['type' => 'error', 'message' => 'The payment page could not be opened. Please try again in a moment.']);
});

test('opening a payment page closes the ones opened before, so only one can be paid', function () {
    [, $organization] = billableDistributor(attributes: ['stripe_id' => 'cus_test123']);
    $plan = Plan::factory()->create();

    $stripe = fakeStripe(fn (string $method, string $path): array => match (true) {
        str_starts_with($path, '/v1/customers/') => ['id' => 'cus_test123', 'object' => 'customer'],
        $method === 'GET' && $path === '/v1/checkout/sessions' => [
            'object' => 'list',
            'url' => '/v1/checkout/sessions',
            'has_more' => false,
            'data' => [['id' => 'cs_old', 'object' => 'checkout.session']],
        ],
        str_ends_with($path, '/expire') => ['id' => 'cs_old', 'object' => 'checkout.session', 'status' => 'expired'],
        default => ['id' => 'cs_new', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_new'],
    });

    $url = app(StartPlanCheckout::class)->handle($organization, $plan, 'monthly', 'https://example.test/billing');

    $requests = array_map(fn (array $request): string => $request['method'].' '.$request['path'], $stripe->requests);

    expect($url)->toBe('https://checkout.stripe.com/c/pay/cs_new')
        ->and($requests)->toContain('POST /v1/checkout/sessions/cs_old/expire')
        ->and(array_search('POST /v1/checkout/sessions/cs_old/expire', $requests))
        ->toBeLessThan(array_search('POST /v1/checkout/sessions', $requests));
});

test('the billing portal opens with the configuration made for this app', function () {
    config(['billing.portal_configuration' => 'bpc_swiss_product_seal']);

    [$owner, $organization] = billableDistributor(attributes: ['stripe_id' => 'cus_test123']);

    $stripe = fakeStripe(fn (): array => [
        'id' => 'bps_1',
        'object' => 'billing_portal.session',
        'url' => 'https://billing.stripe.com/p/session/test',
    ]);

    $this->actingAs($owner)
        ->get(route('organizations.billing.portal', $organization))
        ->assertRedirect('https://billing.stripe.com/p/session/test');

    expect($stripe->requests[0]['params'])->toMatchArray([
        'customer' => 'cus_test123',
        'configuration' => 'bpc_swiss_product_seal',
    ]);
});
