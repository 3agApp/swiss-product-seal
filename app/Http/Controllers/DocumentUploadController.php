<?php

namespace App\Http\Controllers;

use App\Actions\Products\FileProductDocuments;
use App\Enums\ProductDocumentType;
use App\Http\Requests\Products\SaveProductDocumentRequest;
use App\Models\DocumentUpload;
use App\Models\Product;
use App\Support\HeicImage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Take a file sent to a one-time link the MCP server handed out, and file
 * it against the products the link was made for.
 *
 * The link stands in for the person who asked for it: the paper is filed
 * as them, and only against products they may still change when the file
 * arrives.
 */
class DocumentUploadController extends Controller
{
    public function __construct(protected FileProductDocuments $fileDocuments, protected HeicImage $heic) {}

    /**
     * File the uploaded file.
     */
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $upload = DocumentUpload::findOpen($token);

        if ($upload === null) {
            return response()->json(['message' => 'This upload link has been used or has run out. Ask for a new one.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'file' => [
                'required',
                'file',
                'mimes:'.implode(',', SaveProductDocumentRequest::ACCEPTED_KINDS),
                'max:'.SaveProductDocumentRequest::MAX_KILOBYTES,
            ],
        ])->after(function ($validator) use ($request, $upload): void {
            $file = $request->file('file');

            if (! $file instanceof UploadedFile || $validator->errors()->has('file')) {
                return;
            }

            if ($upload->type === ProductDocumentType::ProductImage
                && ! in_array($file->guessExtension(), SaveProductDocumentRequest::PRODUCT_IMAGE_KINDS, true)) {
                $validator->errors()->add('file', 'A product image must be a PNG, JPEG, WebP or HEIC image.');
            }

            if ($this->heic->isHeic($file) && ! $this->heic->canConvert()) {
                $validator->errors()->add('file', 'This is a HEIC photo, which cannot be converted here. Save it as a JPEG and upload it again.');
            }
        });

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $user = $upload->user;
        $organization = $upload->organization;

        $products = Product::query()->whereKey($upload->product_ids)->get()->keyBy('id');
        $products = collect($upload->product_ids)
            ->map(fn (int $id): ?Product => $products->get($id))
            ->filter(fn (?Product $product): bool => $product !== null && Gate::forUser($user)->allows('update', $product))
            ->values();

        if ($products->isEmpty() || ! $organization->isActive() || ! $user->belongsToOrganization($organization)) {
            return response()->json(['message' => 'You may no longer file documents against these products.'], 403);
        }

        /**
         * Claimed before the file is stored, so two requests racing on the
         * same link cannot both file it.
         */
        $claimed = DocumentUpload::query()
            ->whereKey($upload->id)
            ->whereNull('used_at')
            ->update(['used_at' => now()]);

        if ($claimed === 0) {
            return response()->json(['message' => 'This upload link has been used or has run out. Ask for a new one.'], 404);
        }

        /** @var UploadedFile $file */
        $file = $request->file('file');

        try {
            [$document] = $this->fileDocuments->handle(
                $products->first(),
                [['file' => $file, 'type' => $upload->type->value, 'title' => $upload->title]],
                $products->slice(1),
                $user,
                $organization,
            );
        } catch (Throwable $exception) {
            /**
             * Nothing was filed, so the link is handed back for another try.
             * By query, as the claim was: the model never saw used_at set.
             */
            DocumentUpload::query()->whereKey($upload->id)->update(['used_at' => null]);

            throw $exception;
        }

        $upload->productDocument()->associate($document)->save();

        return response()->json([
            'document_id' => $document->id,
            'file_name' => $document->name,
            'product_ids' => $products->pluck('id')->all(),
        ], 201);
    }
}
