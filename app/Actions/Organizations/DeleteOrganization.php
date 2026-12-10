<?php

namespace App\Actions\Organizations;

use App\Enums\SupplierConnectionStatus;
use App\Models\Brand;
use App\Models\Organization;
use App\Models\OrganizationDocument;
use App\Models\Product;
use App\Models\ProductDocument;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Cashier\Subscription;

class DeleteOrganization
{
    /**
     * Delete an organization and wind down what it was party to.
     *
     * The foreign keys carry away everything that belongs to the company
     * alone -- its memberships, invitations, categories, templates, supplier
     * connections, brands and AI provider. Two things they cannot, and this
     * handles both.
     *
     * @param  User|null  $keeping  a user to leave alone, because the caller
     *                              switches them somewhere else afterwards
     */
    public function handle(Organization $organization, ?User $keeping = null): void
    {
        $this->cancelSubscriptions($organization);

        DB::transaction(function () use ($organization, $keeping) {
            User::query()
                ->where('current_organization_id', $organization->id)
                ->when($keeping, fn (Builder $query, User $user) => $query->where('id', '!=', $user->id))
                ->each(fn (User $affectedUser) => $affectedUser->switchToFallbackOrganization($organization));

            /**
             * The trades where this company was the supplier belong to the
             * other side, whose products go on existing. The foreign key
             * only empties the supplier out of them, which would leave them
             * reading as live connections to nobody, so they are ended here.
             */
            $organization->distributorConnections()->update([
                'status' => SupplierConnectionStatus::Revoked,
            ]);

            $this->deleteProducts($organization);

            Storage::disk(ProductDocument::DISK)->deleteDirectory($organization->logoDirectory());

            /**
             * The application's papers and signed declarations go by
             * cascade, which fires no model event, so their directory is
             * cleared here.
             */
            Storage::disk(OrganizationDocument::DISK)->deleteDirectory(OrganizationDocument::directoryFor($organization));

            /**
             * The brands under the company's own trades go with the
             * connections by cascade, which fires no model event, so their
             * logos are taken off the disk here -- once the delete has
             * committed, so a rollback leaves no row pointing at a file
             * that is already gone.
             */
            $brandIds = Brand::query()
                ->whereIn('supplier_connection_id', $organization->supplierConnections()->select('id'))
                ->pluck('id');

            $organization->delete();

            DB::afterCommit(fn () => $brandIds->each(fn (int $brandId) => Storage::disk(ProductDocument::DISK)
                ->deleteDirectory(Brand::LOGO_DIRECTORY.'/'.$brandId)));
        });
    }

    /**
     * Stop billing the company before it goes.
     *
     * Done first and outside the transaction: Stripe cannot be rolled back,
     * and if it cannot be reached the company is better kept than deleted
     * while still being charged.
     */
    private function cancelSubscriptions(Organization $organization): void
    {
        if ($organization->stripe_id === null) {
            return;
        }

        Subscription::query()
            ->where($organization->getForeignKey(), $organization->id)
            ->get()
            ->reject(fn (Subscription $subscription): bool => $subscription->ended())
            ->each(fn (Subscription $subscription) => $subscription->cancelNow());
    }

    /**
     * Take the company's products, and the files filed against them.
     *
     * Products have to go first and by hand. They hold a restrict on the
     * connection, the category and the template they were filed under, all
     * of which the organization's own cascade is about to remove -- so the
     * delete would be refused with the products still pointing at them.
     *
     * The papers go by hand as well: a paper outlives the product it was
     * first filed against when another version still holds it, so no
     * cascade takes it. Every version is the organization's, so every paper
     * linked to one goes. Their files go with the directories, which are
     * cleared first because a query delete fires no model event.
     */
    private function deleteProducts(Organization $organization): void
    {
        $organization->products()
            ->select(['id'])
            ->chunkById(100, function ($products): void {
                $products->each(fn (Product $product) => Storage::disk(ProductDocument::DISK)
                    ->deleteDirectory(ProductDocument::directoryFor($product)));

                ProductDocument::query()
                    ->whereHas('products', fn ($query) => $query->whereIn('products.id', $products->modelKeys()))
                    ->delete();

                Product::whereKey($products->modelKeys())->delete();
            });
    }
}
