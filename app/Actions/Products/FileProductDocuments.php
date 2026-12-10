<?php

namespace App\Actions\Products;

use App\Enums\ProductEventType;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductDocument;
use App\Models\User;
use App\Support\HeicImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * File papers against a product, and against other products alongside it.
 *
 * Used by the product page and by uploads made through the MCP server, so a
 * paper filed either way is stored, linked and written into the history
 * the same way.
 */
class FileProductDocuments
{
    public function __construct(protected ReviewProduct $review, protected HeicImage $heic) {}

    /**
     * Store the files, file them against the product and the others, and
     * write one line of history per paper on each.
     *
     * Whoever calls this has already checked the user may update every one
     * of the products.
     *
     * @param  array<int, array{file: UploadedFile, type: string, title: string|null}>  $documents
     * @param  iterable<int, Product>  $alsoFor
     * @return list<ProductDocument>
     */
    public function handle(Product $product, array $documents, iterable $alsoFor, User $user, Organization $organization): array
    {
        $alsoFor = collect($alsoFor)->reject(fn (Product $other): bool => $other->is($product))->values()->all();
        $rows = [];

        try {
            foreach ($documents as $document) {
                $rows[] = [
                    'product_id' => $product->id,
                    'type' => $document['type'],
                    'title' => $document['title'],
                    'uploaded_by' => $user->id,
                    ...$this->storeFile($document['file'], $product),
                ];
            }

            $created = DB::transaction(function () use ($product, $alsoFor, $rows, $user, $organization): array {
                $created = array_values($product->documents()->createMany($rows));
                $ids = array_map(fn (ProductDocument $document): int => $document->id, $created);

                foreach ($alsoFor as $version) {
                    $version->documents()->attach($ids);
                }

                /**
                 * One line of history per paper rather than one for the
                 * batch: they are filed together but they are read one at a
                 * time, and "who filed this certificate" is the question
                 * the history gets asked.
                 */
                foreach ([$product, ...$alsoFor] as $version) {
                    foreach ($rows as $row) {
                        $version->recordEvent(
                            ProductEventType::DocumentUploaded,
                            $user,
                            $organization,
                            changes: ['document' => ['from' => null, 'to' => $row['name']]],
                        );
                    }
                }

                return $created;
            });
        } catch (Throwable $exception) {
            /**
             * The bytes are written before the rows and cannot be rolled
             * back with them, so they are taken back by hand. Without this a
             * failed batch would leave files on the disk that nothing points
             * at and nothing will ever clean up.
             */
            Storage::disk(ProductDocument::DISK)->delete(array_column($rows, 'path'));

            throw $exception;
        }

        /**
         * Filing a paper is filling the product in, so it withdraws a
         * product the supplier had already offered up the same way editing
         * a field does.
         */
        foreach ([$product, ...$alsoFor] as $version) {
            $this->review->withdrawAfterEdit($version, $user, $organization);
        }

        return $created;
    }

    /**
     * Write an uploaded file to the disk, a HEIC photo as a JPEG.
     *
     * The path on disk is named here, never by the uploader. The name they
     * gave the file is kept in a column and handed back on download, so a
     * filename is something we show, never something that decides a path.
     *
     * @return array{name: string, path: string, mime_type: string, size: int}
     */
    protected function storeFile(UploadedFile $file, Product $product): array
    {
        if (! $this->heic->isHeic($file)) {
            $path = $file->store(ProductDocument::directoryFor($product), ProductDocument::DISK);

            if ($path === false) {
                throw new RuntimeException('The uploaded file could not be written.');
            }

            return [
                'name' => $file->getClientOriginalName(),
                'path' => $path,
                'mime_type' => $file->getClientMimeType(),
                'size' => (int) $file->getSize(),
            ];
        }

        $jpeg = $this->heic->toJpeg((string) $file->get());
        $path = ProductDocument::directoryFor($product).'/'.Str::random(40).'.jpg';

        if (! Storage::disk(ProductDocument::DISK)->put($path, $jpeg)) {
            throw new RuntimeException('The converted photo could not be written.');
        }

        return [
            'name' => $this->heic->jpegName($file->getClientOriginalName()),
            'path' => $path,
            'mime_type' => 'image/jpeg',
            'size' => strlen($jpeg),
        ];
    }
}
