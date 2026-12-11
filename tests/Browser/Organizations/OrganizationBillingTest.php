<?php

use App\Models\Organization;
use App\Models\Plan;
use App\Models\Product;

test('the owner compares plans by interval and sees what the organization uses', function () {
    [$user, $organization] = newOrganizationMember(organizationAttributes: Organization::factory()->billable()->raw());

    Plan::factory()->create([
        'name' => 'Starter',
        'monthly_price' => 4900,
        'yearly_price' => 49000,
        'max_products' => 25,
        'max_members' => 3,
        'sort_order' => 1,
    ]);
    Plan::factory()->unlimited()->create(['name' => 'Business', 'sort_order' => 2]);
    Product::factory()->for($organization)->count(2)->create();

    $this->actingAs($user);

    $page = visit(route('organizations.billing.show', $organization));

    $page->assertSee('Plan and billing')
        ->assertSee('Your organization is read-only')
        ->assertSee('Starter')
        ->assertSee('Business')
        ->assertSee('25 products')
        ->assertSee('Unlimited team members')
        ->assertSeeIn('@billing-usage-products', '2 (no plan yet)')
        ->assertSee('/ month')
        ->click('@billing-interval-yearly')
        ->assertSee('/ year')
        ->assertSee('Choose Starter')
        ->assertSee('Your organization is read-only until a plan is chosen.')
        ->assertNoJavaScriptErrors();
});

test('a distributor at its product limit is pointed at the plans instead of a new product', function () {
    [$user, $organization] = newOrganizationMember(organizationAttributes: Organization::factory()->billable()->raw());
    subscribeTo($organization, Plan::factory()->create(['name' => 'Starter', 'max_products' => 1]));
    Product::factory()->for($organization)->create();

    $this->actingAs($user);

    $page = visit(route('products.index', ['current_organization' => $organization->slug]));

    $page->assertMissing('@products-new-product-button')
        ->assertSee('Your plan allows 1 product. Upgrade your plan to add more.')
        ->click('@plan-limit-products-upgrade')
        ->assertSee('Plan and billing')
        ->assertSeeIn('@billing-usage-products', '1 of 1')
        ->assertSee('Current plan')
        ->assertNoJavaScriptErrors();
});

test('a distributor issuing more labels than its plan has left is told what is left, then pointed at the plans', function () {
    [$user, $organization] = newOrganizationMember(organizationAttributes: Organization::factory()->billable()->raw());
    subscribeTo($organization, Plan::factory()->create(['name' => 'Starter', 'max_serial_labels_per_month' => 10]));

    $product = Product::factory()->for($organization)->create([
        'supplier_connection_id' => newSupplierConnection($organization)->id,
    ]);

    $this->actingAs($user);

    $page = visit(route('products.edit', ['current_organization' => $organization->slug, 'product' => $product->id, 'tab' => 'public']));

    $page->assertMissing('@plan-limit-serial_labels')
        ->fill('@label-issued-for', 'Spielwaren Muster AG')
        ->fill('@label-quantity', '12')
        ->click('@label-issue')
        ->assertSee('Your plan has 10 serialised labels left this month.')
        ->fill('@label-quantity', '10')
        ->click('@label-issue')
        ->assertSee('10 boxes')
        ->assertSee('Your plan allows 10 serialised labels a month. Upgrade your plan to issue more.')
        ->click('@plan-limit-serial_labels-upgrade')
        ->assertSee('Plan and billing')
        ->assertSeeIn('@billing-usage-serial_labels', '10 of 10')
        ->assertNoJavaScriptErrors();
});
