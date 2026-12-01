<?php

namespace App\Actions\Products;

use App\Enums\ProductEventType;
use App\Enums\ProductReviewStatus;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductFamily;
use App\Models\ProductTranslation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Add a version of a product, starting from one that already exists.
 *
 * A new version is mostly the old one -- the same texts, the same
 * declaration, the same manual -- with a few papers swapped out. So the
 * details are copied and every paper is shared rather than copied: the ones
 * that still hold are renewed once for both, and the ones that changed are
 * taken off the new version and replaced.
 *
 * The identifiers are left empty. Each version is its own article with its
 * own barcode, and a copied EAN would have two products answer to the same
 * one -- on a scan and on the next import.
 *
 * What was decided about the old version is not carried over either: the
 * new one starts as a draft, with the seal its own review gives it, no
 * serials and no AI readings.
 */
class CreateProductVersion
{
    /**
     * The columns a new version does not take from the one it starts from.
     *
     * @var list<string>
     */
    public const array NOT_COPIED = [
        'uuid',
        'version_label',
        'ean',
        'internal_article_number',
        'supplier_article_number',
        'order_number',
        'review_status',
        'submitted_at',
        'reviewed_at',
        'seal_override',
        'seal_override_reason',
        'seal_overridden_by',
        'seal_overridden_at',
    ];

    /**
     * Add the version, and put both in one family if they were not already.
     *
     * The source keeps the name it has. One that has none is given the one
     * it was named in the same go, and only "Version 1" when nobody said:
     * the product being copied is not necessarily the first edition.
     */
    public function handle(Product $source, string $versionLabel, User $actor, Organization $organization, ?string $sourceLabel = null): Product
    {
        return DB::transaction(function () use ($source, $versionLabel, $actor, $organization, $sourceLabel): Product {
            /**
             * Locked so two people adding a version to the same product at
             * once end up in one family rather than two.
             */
            $source = Product::query()->whereKey($source->id)->lockForUpdate()->firstOrFail();

            if ($source->product_family_id === null) {
                $family = ProductFamily::query()->create([
                    'organization_id' => $source->organization_id,
                    'name' => $source->name,
                ]);

                $source->forceFill(['product_family_id' => $family->id])->save();
            }

            if (blank($source->version_label)) {
                $source->forceFill(['version_label' => filled($sourceLabel) ? $sourceLabel : __('Version 1')])->save();
            }

            $version = $source->replicate(self::NOT_COPIED);
            $version->forceFill([
                'version_label' => $versionLabel,
                'review_status' => ProductReviewStatus::Draft,
            ])->save();

            $source->translations->each(function (ProductTranslation $translation) use ($version): void {
                $copy = $translation->replicate();
                $copy->product_id = $version->id;
                $copy->save();
            });

            $version->documents()->attach($source->documents()->pluck('product_documents.id'));

            $version->recordEvent(ProductEventType::Created, $actor, $organization);
            $version->recordEvent(ProductEventType::VersionCreated, $actor, $organization, note: __('Copied from :version.', [
                'version' => $source->displayName(),
            ]));
            $source->recordEvent(ProductEventType::VersionCreated, $actor, $organization, note: $version->displayName());

            return $version;
        });
    }
}
