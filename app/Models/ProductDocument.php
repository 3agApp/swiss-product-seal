<?php

namespace App\Models;

use App\Enums\DocumentPreviewKind;
use App\Enums\ProductDocumentType;
use App\Support\Watermark;
use Carbon\CarbonImmutable;
use Database\Factories\ProductDocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;

/**
 * A paper filed against a product: a test report, a declaration of
 * conformity, a manual, an image of the packaging.
 *
 * One paper may be filed against several versions of a product -- the
 * links say which -- so renaming, publishing or deleting it changes it for
 * every one of them.
 *
 * The row records where the file is and what it was called; the file itself
 * sits on the private disk and is only ever handed over through an
 * authorized download.
 *
 * @property int $id
 * @property int|null $product_id
 * @property int|null $uploaded_by
 * @property ProductDocumentType $type
 * @property string $name
 * @property string|null $title
 * @property string $path
 * @property string|null $source_url
 * @property string $mime_type
 * @property int $size
 * @property bool $is_public
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Product|null $product
 * @property-read Collection<int, Product> $products
 * @property-read User|null $uploader
 * @property-read Collection<int, ProductDocumentAnalysis> $analyses
 * @property-read ProductDocumentAnalysis|null $latestAnalysis
 */
#[Fillable(['product_id', 'type', 'name', 'title', 'path', 'source_url', 'mime_type', 'size', 'uploaded_by'])]
class ProductDocument extends Model
{
    /** @use HasFactory<ProductDocumentFactory> */
    use HasFactory;

    /**
     * The disk the files are kept on.
     *
     * Private on purpose. A declaration of conformity names a manufacturer,
     * a test house and a product that may not be on sale yet, and none of
     * that may be readable by whoever guesses the URL.
     */
    public const string DISK = 'local';

    /**
     * The directory one product's files are kept in.
     */
    public static function directoryFor(Product $product): string
    {
        return "product-documents/{$product->id}";
    }

    /**
     * Give a new file its kind's visibility, and take the file with the row.
     *
     * The delete takes the file's watermarked copies with it. It only
     * fires when a document is deleted on its own, so a product taken away
     * deletes the papers only it was holding first: see clearAwayFor().
     */
    protected static function booted(): void
    {
        /**
         * A file that is not told otherwise takes its kind's default, so
         * every way of filing one -- upload, import -- agrees on it.
         */
        static::creating(function (ProductDocument $document) {
            if (! array_key_exists('is_public', $document->getAttributes())) {
                $document->is_public = $document->type->isPublicByDefault();
            }
        });

        static::deleted(function (ProductDocument $document) {
            Storage::disk(self::DISK)->delete($document->path);
            Watermark::forget($document);
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ProductDocumentType::class,
            'size' => 'integer',
            'is_public' => 'boolean',
        ];
    }

    /**
     * Get how this file would be shown unopened, or null if it cannot be.
     */
    public function previewKind(): ?DocumentPreviewKind
    {
        return DocumentPreviewKind::forContentType($this->mime_type);
    }

    /**
     * Determine if this file could be shown on the public page.
     *
     * Only what a browser can show unopened, because the public page offers
     * a preview and never a download: a PDF or a picture. A Word or Excel
     * file could only ever be handed over, so it is never released.
     */
    public function canBePublished(): bool
    {
        return $this->previewKind() !== null;
    }

    /**
     * Get the name the document is shown under outside the team.
     *
     * The title somebody gave it, or else the kind of document. Never the
     * uploaded filename, which is whatever the scanner or the test house
     * happened to call it.
     */
    public function publicName(): string
    {
        return filled($this->title) ? (string) $this->title : $this->type->label();
    }

    /**
     * Get the filename the public copy is served under.
     *
     * The public name with the original file's extension, so a reader
     * saving what the browser shows gets something they can recognise.
     *
     * A title is free text and may say "EN 71-1/2", but a filename may not
     * carry a path separator or a control character -- the response header
     * refuses one outright -- so those are turned into dashes and spaces.
     */
    public function publicFileName(): string
    {
        $base = trim((string) preg_replace(['/[\/\\\\]+/', '/[\x00-\x1F\x7F]+/'], ['-', ' '], $this->publicName()));
        $base = $base === '' ? $this->type->label() : $base;
        $extension = strtolower(pathinfo($this->name, PATHINFO_EXTENSION));

        return $extension === '' ? $base : $base.'.'.$extension;
    }

    /**
     * Get the content type a preview of this file is served under.
     */
    public function previewContentType(): ?string
    {
        return DocumentPreviewKind::contentTypeFor($this->mime_type);
    }

    /**
     * Clear away the papers a product is the only one holding, files and
     * all, before the product goes.
     *
     * The links go with the product through the foreign key, which no model
     * event sees, so a paper left linked to nothing would stay on the disk
     * for good. A paper another version still holds is left where it is,
     * and so is the directory, while one of those is still kept in it.
     * Otherwise the directory goes too, with anything else left in it.
     */
    public static function clearAwayFor(Product $product): void
    {
        static::query()
            ->whereHas('products', fn ($query) => $query->whereKey($product->id))
            ->whereDoesntHave('products', fn ($query) => $query->whereKeyNot($product->id))
            ->get()
            ->each(fn (ProductDocument $document) => $document->delete());

        $directory = static::directoryFor($product);

        /**
         * The directory is named by the product's id alone, so it carries
         * no character LIKE would read as a wildcard.
         */
        if (! static::query()->where('path', 'like', $directory.'/%')->exists()) {
            Storage::disk(self::DISK)->deleteDirectory($directory);
        }
    }

    /**
     * Get the product the document was first filed against, while it is
     * still there.
     *
     * Only where it came from. Which products it belongs to is products().
     *
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Get every product the document is filed against.
     *
     * @return BelongsToMany<Product, $this>
     */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'product_document_links')->withTimestamps();
    }

    /**
     * Get the user who filed the document, while there still is one.
     *
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /**
     * Get every AI reading of this paper, newest first.
     *
     * @return HasMany<ProductDocumentAnalysis, $this>
     */
    public function analyses(): HasMany
    {
        return $this->hasMany(ProductDocumentAnalysis::class)->latest('id');
    }

    /**
     * Get the most recent AI reading of this paper.
     *
     * @return HasOne<ProductDocumentAnalysis, $this>
     */
    public function latestAnalysis(): HasOne
    {
        return $this->hasOne(ProductDocumentAnalysis::class)->latestOfMany();
    }
}
