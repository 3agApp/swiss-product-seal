<?php

use App\Enums\OrganizationRole;
use App\Models\Product;
use Inertia\Testing\AssertableInertia as Assert;

test('the seal prints on A4 sheets of HERMA round 40 mm labels, at actual size', function () {
    [$user, $organization] = newOrganizationMember();

    $response = $this
        ->actingAs($user)
        ->get(route('seal-stickers.pdf', ['current_organization' => $organization->slug, 'sheets' => 3]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'inline; filename=swiss-product-seal-stickers-40mm.pdf');

    $pdf = $response->getContent();

    /**
     * A4 is 595.28 x 841.89 points. Pages are counted on the page objects,
     * because the content is compressed inside the stream.
     */
    expect($pdf)->toStartWith('%PDF-')
        ->toMatch('/MediaBox\s*\[\s*0(\.\d+)?\s+0(\.\d+)?\s+595(\.\d+)?\s+841(\.\d+)?\s*\]/')
        ->and(preg_match_all('/\/Type\s*\/Page[^s]/', $pdf))->toBe(3)
        /** The artwork is embedded once however many seals it is drawn as. */
        ->and(preg_match_all('/\/Subtype\s*\/Image/', $pdf))->toBeLessThanOrEqual(2)
        /** Printed at actual size, or the seals shrink off the die-cut circles. */
        ->and($pdf)->toMatch('/\/PrintScaling\s*\/None/');
});

test('the seal also prints on HERMA round 20 mm labels, for smaller packaging', function () {
    [$user, $organization] = newOrganizationMember();

    $pdf = $this
        ->actingAs($user)
        ->get(route('seal-stickers.pdf', ['current_organization' => $organization->slug, 'size' => 20, 'sheets' => 2]))
        ->assertOk()
        ->assertHeader('Content-Disposition', 'inline; filename=swiss-product-seal-stickers-20mm.pdf')
        ->getContent();

    expect(preg_match_all('/\/Type\s*\/Page[^s]/', $pdf))->toBe(2)
        ->and($pdf)->toMatch('/\/PrintScaling\s*\/None/');
});

test('only the sizes on offer can be printed', function () {
    [$user, $organization] = newOrganizationMember();

    $this
        ->actingAs($user)
        ->get(route('seal-stickers.pdf', ['current_organization' => $organization->slug, 'size' => 30]))
        ->assertSessionHasErrors('size');
});

test('one sheet is printed when no number is given', function () {
    [$user, $organization] = newOrganizationMember();

    $pdf = $this
        ->actingAs($user)
        ->get(route('seal-stickers.pdf', ['current_organization' => $organization->slug]))
        ->assertOk()
        ->getContent();

    expect(preg_match_all('/\/Type\s*\/Page[^s]/', $pdf))->toBe(1);
});

test('a print is between one sheet and the most there may be', function (int $sheets) {
    [$user, $organization] = newOrganizationMember();

    $this
        ->actingAs($user)
        ->get(route('seal-stickers.pdf', ['current_organization' => $organization->slug, 'sheets' => $sheets]))
        ->assertSessionHasErrors('sheets');
})->with([0, 21]);

test('the sheet centres each seal on its die-cut circle, a little over the cut', function () {
    $html = view('seal-stickers', [
        'grid' => config('labels.seal_sheets.40'),
        'sheets' => 1,
        'seal' => public_path('brand/siegel_farbig_hell.png'),
    ])->render();

    /**
     * 16 mm in and 13.5 mm down, a 40 mm circle every 46 mm, less the
     * 0.4 mm the artwork runs past the cut all round.
     */
    expect(substr_count($html, 'class="seal"'))->toBe(24)
        ->and($html)->toContain('width: 40.8mm;')
        ->toContain('left: 15.6mm; top: 13.1mm;')
        ->toContain('left: 61.6mm; top: 13.1mm;')
        ->toContain('left: 153.6mm; top: 13.1mm;')
        ->toContain('left: 15.6mm; top: 59.1mm;')
        ->toContain('left: 153.6mm; top: 243.1mm;');
});

test('the 20 mm sheet places 96 seals on HERMA No. 4386\'s circles', function () {
    $html = view('seal-stickers', [
        'grid' => config('labels.seal_sheets.20'),
        'sheets' => 1,
        'seal' => public_path('brand/siegel_farbig_hell.png'),
    ])->render();

    /**
     * 16.11 mm in and 14.53 mm down, a 20 mm circle every 22.54 mm, less
     * the 0.4 mm bleed.
     */
    expect(substr_count($html, 'class="seal"'))->toBe(96)
        ->and($html)->toContain('width: 20.8mm;')
        ->toContain('left: 15.71mm; top: 14.13mm;')
        ->toContain('left: 38.25mm; top: 14.13mm;')
        ->toContain('left: 173.49mm; top: 262.07mm;');
});

test('the sheets fill the page as HERMA lays them out, margin to margin', function (int $diameter) {
    $grid = config("labels.seal_sheets.{$diameter}");

    $width = 2 * $grid['left'] + $grid['columns'] * $grid['diameter'] + ($grid['columns'] - 1) * $grid['gap'];
    $height = 2 * $grid['top'] + $grid['rows'] * $grid['diameter'] + ($grid['rows'] - 1) * $grid['gap'];

    expect(round($width, 2))->toBe(210.0)->and(round($height, 2))->toBe(297.0);
})->with([40, 20]);

test('the page seals are printed from opens for a distributor\'s owners and admins', function (OrganizationRole $role) {
    [$user, $organization] = newOrganizationMember($role);

    $this
        ->actingAs($user)
        ->get(route('seal-stickers.index', ['current_organization' => $organization->slug]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('seal-stickers/index')
            ->where('sizes', [
                ['diameter' => 40, 'perSheet' => 24],
                ['diameter' => 20, 'perSheet' => 96],
            ])
            ->where('maxSheets', 20));
})->with([OrganizationRole::Owner, OrganizationRole::Admin]);

test('a member who cannot work on products cannot print seals', function () {
    [$user, $organization] = newOrganizationMember(OrganizationRole::Member);

    $this->actingAs($user)
        ->get(route('seal-stickers.index', ['current_organization' => $organization->slug]))
        ->assertForbidden();

    $this->actingAs($user)
        ->get(route('seal-stickers.pdf', ['current_organization' => $organization->slug]))
        ->assertForbidden();
});

test('a supplier cannot print the distributor\'s seals', function () {
    [$user, $supplier] = newSupplierMember();

    $this->actingAs($user)
        ->get(route('seal-stickers.index', ['current_organization' => $supplier->slug]))
        ->assertForbidden();

    $this->actingAs($user)
        ->get(route('seal-stickers.pdf', ['current_organization' => $supplier->slug]))
        ->assertForbidden();
});

test('the product page knows how seals are printed', function () {
    [$user, $organization] = newOrganizationMember();
    $connection = newSupplierConnection($organization);

    $product = Product::factory()->for($organization)->create([
        'supplier_connection_id' => $connection->id,
    ]);

    $this
        ->actingAs($user)
        ->get(route('products.edit', ['current_organization' => $organization->slug, 'product' => $product->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('sealStickers.sizes.1', ['diameter' => 20, 'perSheet' => 96])
            ->where('sealStickers.maxSheets', 20));
});
