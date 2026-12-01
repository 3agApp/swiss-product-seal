<?php

use App\Enums\ProductDocumentType;
use App\Models\Product;
use App\Models\ProductDocument;
use App\Models\ProductFamily;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Storage;

/**
 * The demo catalog is what the interface is judged by, so it has to read the
 * way real data does: every paper listed on a product, and some products in
 * versions that share their papers.
 *
 * The disk is faked before seeding. The seeder clears the documents
 * directory first, which on the real disk is the developer's own files.
 */
test('the demo catalog files every paper against a product and gives some products a second version', function () {
    Storage::fake(ProductDocument::DISK);

    $this->seed(DemoSeeder::class);

    expect(ProductDocument::query()->doesntHave('products')->count())->toBe(0)
        ->and(ProductDocument::query()->count())->toBeGreaterThan(0)
        ->and(ProductFamily::query()->count())->toBe(3);

    ProductFamily::query()->with('products')->get()->each(function (ProductFamily $family): void {
        [$original, $version] = $family->products->all();

        expect([$original->version_label, $version->version_label])->toBe(['2024', '2025'])
            ->and($version->ean)->not->toBeNull()
            ->and($version->ean)->not->toBe($original->ean);

        $shared = $original->documents->modelKeys();
        $own = $version->documents->modelKeys();

        expect(array_intersect($shared, $own))->not->toBeEmpty();

        if ($original->documents->contains('type', ProductDocumentType::TestReport)) {
            $reports = fn (Product $product): array => $product->documents
                ->where('type', ProductDocumentType::TestReport)
                ->modelKeys();

            expect(array_intersect($reports($original), $reports($version)))->toBe([]);
        }
    });
});
