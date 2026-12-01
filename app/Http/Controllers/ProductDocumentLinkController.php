<?php

namespace App\Http\Controllers;

use App\Actions\Products\ReviewProduct;
use App\Enums\ProductEventType;
use App\Http\Requests\Products\LinkProductDocumentRequest;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductDocument;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Which versions of a product one paper is filed against.
 *
 * Sharing a paper files it against another version as it is; taking it off
 * one version leaves it on the others. Neither touches the file. Both are
 * a change to the versions' papers, so both withdraw a version that was
 * waiting on review, the same way an upload does.
 */
class ProductDocumentLinkController extends Controller
{
    public function __construct(protected ReviewProduct $review)
    {
        //
    }

    /**
     * File the paper against other versions of the product too.
     */
    public function store(LinkProductDocumentRequest $request, Organization $currentOrganization, Product $product, ProductDocument $document): RedirectResponse
    {
        $targets = Product::query()
            ->whereKey($request->productIds())
            ->whereDoesntHave('documents', fn ($query) => $query->whereKey($document->id))
            ->get();

        foreach ($targets as $target) {
            Gate::authorize('update', $target);
        }

        DB::transaction(function () use ($targets, $document, $request, $currentOrganization) {
            foreach ($targets as $target) {
                $target->documents()->attach($document->id);

                $target->recordEvent(
                    ProductEventType::DocumentLinked,
                    $request->user(),
                    $currentOrganization,
                    changes: ['document' => ['from' => null, 'to' => $document->name]],
                );
            }
        });

        foreach ($targets as $target) {
            $this->review->withdrawAfterEdit($target, $request->user(), $currentOrganization);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => trans_choice('Document shared with 1 more version.|Document shared with :count more versions.', $targets->count()),
        ]);

        return back();
    }

    /**
     * Take the paper off this version, and leave it on the others.
     *
     * Refused for the last version holding it: a paper filed against
     * nothing is a file nobody can reach. Deleting it is the way to be rid
     * of it.
     */
    public function destroy(Request $request, Organization $currentOrganization, Product $product, ProductDocument $document): RedirectResponse
    {
        Gate::authorize('update', $product);

        $removed = DB::transaction(function () use ($product, $document, $request, $currentOrganization): bool {
            ProductDocument::query()->whereKey($document->id)->lockForUpdate()->first();

            if ($document->products()->count() < 2) {
                return false;
            }

            $product->documents()->detach($document->id);

            $product->recordEvent(
                ProductEventType::DocumentUnlinked,
                $request->user(),
                $currentOrganization,
                changes: ['document' => ['from' => $document->name, 'to' => null]],
            );

            return true;
        });

        if (! $removed) {
            throw ValidationException::withMessages([
                'document' => __('This is the only version holding the document. Delete it instead.'),
            ]);
        }

        $this->review->withdrawAfterEdit($product, $request->user(), $currentOrganization);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Document removed from this version.')]);

        return to_route('products.edit', [
            'current_organization' => $currentOrganization->slug,
            'product' => $product->id,
            'tab' => 'documents',
        ]);
    }
}
