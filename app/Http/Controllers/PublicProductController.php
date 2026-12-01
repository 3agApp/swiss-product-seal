<?php

namespace App\Http\Controllers;

use App\Data\ProductSeal;
use App\Enums\DocumentPreviewKind;
use App\Enums\OrganizationPermission;
use App\Enums\ProductDocumentType;
use App\Enums\ProductUnitStatus;
use App\Models\Product;
use App\Models\ProductDocument;
use App\Models\ProductUnit;
use App\Models\ProductUnitCheck;
use App\Models\User;
use App\Notifications\Products\UnitReported;
use App\Support\PublicImage;
use App\Support\Turnstile;
use App\Support\UnitDevice;
use App\Support\UnitNetwork;
use App\Support\UnitSerial;
use App\Support\Watermark;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The page a product answers to in public: what the article is, and where
 * its compliance check stands.
 *
 * Reachable by anyone holding the link and by nobody else guessing one,
 * which is what the uuid is for. Everything on it is chosen rather than
 * filtered out: the article's name, its maker, the numbers printed on the
 * box, its pictures, and the seal. Who supplies it, what it cost, how many
 * there are and every paper filed against it stay behind the login, because
 * none of that is the reader's business and some of it is the distributor's
 * trade to protect.
 */
class PublicProductController extends Controller
{
    /**
     * The session key a check's result is handed to the next page under.
     */
    protected const string RESULT_KEY = 'unit_check_result';

    /**
     * The session key the check a buyer may report is kept under.
     *
     * Kept in the session rather than sent back by the page, so only the
     * browser that made a check can report it, and only that check.
     */
    protected const string REPORTABLE_KEY = 'unit_report_check';

    /**
     * The session key that says a report was just sent.
     */
    protected const string REPORT_SENT_KEY = 'unit_report_sent';

    /**
     * Show the product's public page.
     */
    public function show(Request $request, Product $product): Response
    {
        return Inertia::render('products/public', [
            ...$this->toPageArray($product),
            'serial' => null,
            'checkResult' => $this->pullResult($request, $product),
            'reportSent' => $this->reportSent($request, $product),
        ]);
    }

    /**
     * Show the product's public page, as read off one packet's label.
     *
     * The same page, with the label's serial filled into the check form and
     * nothing else: whether the packet is genuine is only ever the answer
     * to a check somebody asked for, never something a scan gives away.
     */
    public function unit(Request $request, Product $product, string $serial): Response
    {
        $normalized = UnitSerial::normalize($serial);

        return Inertia::render('products/public', [
            ...$this->toPageArray($product),
            'serial' => $normalized === null ? $serial : UnitSerial::format($normalized),
            'checkResult' => $this->pullResult($request, $product),
            'reportSent' => $this->reportSent($request, $product),
        ]);
    }

    /**
     * Check a serial against this product, and show what the check found.
     *
     * Turnstile is asked before the serial is even looked at, so walking
     * through serials costs a solved widget each. A serial issued for
     * some other product reads exactly like one nobody issued: a label
     * copied off another article is not genuine for this one, and saying
     * which article it does belong to would hand a counterfeiter a list of
     * working codes.
     *
     * Another version of the same product is not another article. A buyer
     * holding the 2025 box who reached the 2024 page -- a shared link, an
     * old bookmark -- has a genuine code, and being told otherwise would be
     * a false alarm. The check is made, and the reader is taken to the
     * version the code belongs to, with a note saying so: that version's
     * papers are the ones that cover the box in their hand.
     *
     * The answer travels to the next page in the session rather than the
     * address, so it is shown once, to whoever asked, and a shared link
     * shows nothing.
     */
    public function check(Request $request, Product $product): RedirectResponse
    {
        $request->validate([
            'serial' => ['required', 'string', 'max:32'],
        ], [
            'serial.required' => __('Enter the serial printed beside the QR code.'),
        ]);

        if (! Turnstile::verify($request->string(Turnstile::RESPONSE_FIELD)->toString(), $request->ip(), Turnstile::UNIT_CHECK_ACTION)) {
            throw ValidationException::withMessages([
                'turnstile' => __('We could not confirm you are a person. Wait for the security check to finish, then press Check again.'),
            ]);
        }

        $typed = $request->string('serial')->toString();
        $unit = $this->findUnit($product, $typed);
        $version = $unit === null || $unit->product_id === $product->id ? $product : $unit->product;

        if ($unit === null) {
            $request->session()->flash(self::RESULT_KEY, [
                'product' => $product->uuid,
                'serial' => $typed,
                'status' => ProductUnitStatus::Unknown->value,
                'checkedAt' => null,
                'earlierChecks' => 0,
                'history' => [],
                'reportable' => false,
            ]);
            $request->session()->forget(self::REPORTABLE_KEY);

            return back();
        }

        $device = UnitDevice::hash($request);
        $result = $unit->check($device, UnitNetwork::hash($request));
        $reportable = $result['status'] === ProductUnitStatus::CheckedElsewhere
            && $result['checkId'] !== null
            && ! $unit->reportedFrom($device);

        $checkId = $result['checkId'];
        unset($result['checkId']);

        $answer = [
            'product' => $version->uuid,
            'serial' => $unit->formattedSerial(),
            ...$result,
            'status' => $result['status']->value,
            'reportable' => $reportable,
            /**
             * The version the reader was taken to, when the code belongs to
             * another version than the page it was typed on.
             */
            'otherVersion' => $version->is($product) ? null : ($version->version_label ?? $version->name),
        ];

        $request->session()->flash(self::RESULT_KEY, $answer);

        /**
         * The answer is kept beside the check, so the page a report goes
         * back to can show it again: a flashed answer lasts one page.
         */
        if ($reportable) {
            $request->session()->put(self::REPORTABLE_KEY, [
                'product' => $version->uuid,
                'unit' => $unit->id,
                'check' => $checkId,
                'result' => $answer,
            ]);
        } else {
            $request->session()->forget(self::REPORTABLE_KEY);
        }

        return redirect()->to($unit->setRelation('product', $version)->url());
    }

    /**
     * Report that the packet just checked was checked before, and not by
     * the reader.
     *
     * Only the check this browser just made can be reported, and only once:
     * which check that is comes out of the session, not the form. The
     * check behind it already passed Turnstile, so the report does not
     * ask again. The distributor's people who look after the product hear
     * about it by mail, and it shows on the run's page.
     */
    public function report(Request $request, Product $product): RedirectResponse
    {
        $reportable = $request->session()->get(self::REPORTABLE_KEY);

        /**
         * Show the check's answer again on the page the reader goes back
         * to, so it is still in front of them beside the form.
         */
        if (is_array($reportable) && ($reportable['product'] ?? null) === $product->uuid && is_array($reportable['result'] ?? null)) {
            $request->session()->flash(self::RESULT_KEY, $reportable['result']);
        }

        $validated = $request->validate([
            'message' => ['nullable', 'string', 'max:1000'],
            /**
             * Strict, and with nothing that could make a link: the address
             * goes into a mail the distributor reads, and the plain RFC
             * rule lets a quoted part like "[click](https://...)" through.
             */
            'contact_email' => ['nullable', 'string', 'email:strict', 'not_regex:/[\[\]()<>"\\\\]/', 'max:255'],
        ]);

        $check = is_array($reportable) && ($reportable['product'] ?? null) === $product->uuid
            ? ProductUnitCheck::query()
                ->whereKey($reportable['check'] ?? null)
                ->where('product_unit_id', $reportable['unit'] ?? null)
                ->whereHas('unit', fn ($query) => $query->where('product_id', $product->id))
                ->with('unit.batch')
                ->first()
            : null;

        $nothingToReport = ValidationException::withMessages([
            'report' => __('There is no check to report. Check the serial again first.'),
        ]);

        if ($check === null || $check->report()->exists() || $check->unit->reportedFrom($check->device_hash)) {
            throw $nothingToReport;
        }

        /**
         * Reported a little earlier, the distributor has already heard: the
         * new report is kept and shown on the run's page, without another mail.
         */
        $recentlyReported = $check->unit->reports()->where('created_at', '>=', now()->subDay())->exists();

        /**
         * The unique index settles two sends of the same form racing each
         * other: the one that loses is told what a repeat is told.
         */
        try {
            $report = $check->unit->reports()->create([
                'product_unit_check_id' => $check->id,
                'message' => $validated['message'] ?? null,
                'contact_email' => $validated['contact_email'] ?? null,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw $nothingToReport;
        }

        $request->session()->forget(self::REPORTABLE_KEY);
        $request->session()->flash(self::REPORT_SENT_KEY, $product->uuid);

        $result = $request->session()->get(self::RESULT_KEY);

        if (is_array($result)) {
            $request->session()->flash(self::RESULT_KEY, [...$result, 'reportable' => false]);
        }

        if (! $recentlyReported) {
            $distributor = $product->organization;
            $recipients = $distributor->members()
                ->get()
                ->filter(fn (User $member): bool => $member->hasOrganizationPermission($distributor, OrganizationPermission::UpdateProduct));

            Notification::send($recipients, new UnitReported($report, $check->unit->setRelation('product', $product)));
        }

        return redirect()->to($check->unit->url());
    }

    /**
     * Whether a report about this product was just sent from this browser.
     */
    protected function reportSent(Request $request, Product $product): bool
    {
        return $request->session()->get(self::REPORT_SENT_KEY) === $product->uuid;
    }

    /**
     * Take the result of the check that was just made, if it was made on
     * this product's page.
     *
     * Read back as it was written by check(), which is the only writer of
     * the key; the page is what gives it a shape.
     *
     * @return array<string, mixed>|null
     */
    protected function pullResult(Request $request, Product $product): ?array
    {
        $result = $request->session()->get(self::RESULT_KEY);

        if (! is_array($result) || ($result['product'] ?? null) !== $product->uuid) {
            return null;
        }

        unset($result['product']);

        return $result;
    }

    /**
     * Show a PDF the distributor released to the public page, inside the
     * page's own viewer.
     *
     * Only a PDF marked public, checked here rather than trusted from the
     * route, like the pictures. A Word or Excel file cannot carry the
     * watermark, so it is never handed out here even if it was released
     * before that rule.
     *
     * Always inline and never as an attachment: the page previews its
     * papers and offers nothing to download. Served under the PDF type
     * whatever the column says, and never the original: a file that could
     * not be stamped is a missing page.
     */
    public function document(Product $product, ProductDocument $document): StreamedResponse
    {
        abort_unless($document->is_public && $document->previewKind() === DocumentPreviewKind::Pdf, 404);

        $path = Watermark::forPublic($document);

        abort_if($path === null, 404);

        return Storage::disk(ProductDocument::DISK)->response($path, $document->publicFileName(), [
            'Content-Type' => 'application/pdf',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    /**
     * Show one of the product's released pictures: of the article, of its
     * warning, or a paper that was filed as a scan.
     *
     * The kind of file is checked here rather than trusted from the route,
     * so a Word file released before the rule is still not reachable this
     * way.
     */
    public function image(Product $product, ProductDocument $document): StreamedResponse
    {
        abort_unless($document->is_public && $document->previewKind() === DocumentPreviewKind::Image, 404);

        /**
         * Everything goes out watermarked but a warning image: that is a
         * small safety symbol, and a stamp across it would only make it
         * harder to read.
         */
        $path = $document->type === ProductDocumentType::SafetyImage
            ? $document->path
            : Watermark::forPublic($document);

        abort_if($path === null, 404);

        /**
         * The type from the allowlist rather than from the column, for the
         * same reason the private preview does it: the stored type is
         * whatever the uploading browser claimed.
         */
        return PublicImage::response(
            ProductDocument::DISK,
            $path,
            $document->publicFileName(),
            (string) $document->previewContentType(),
        );
    }

    /**
     * Show the logo of the product's brand.
     *
     * Reached through the product rather than the brand, so the only logos
     * anybody can fetch without a login are those of brands already named
     * on a public page.
     */
    public function brandLogo(Product $product): StreamedResponse
    {
        $brand = $product->brand;

        abort_if($brand === null || $brand->logo_path === null, 404);

        return $brand->logoResponse();
    }

    /**
     * Get what the public page shows about the product itself.
     *
     * @return array{product: array{uuid: string, name: string, versionLabel: string|null, brand: string|null, brandLogoUrl: string|null, ean: string|null, internal_article_number: string|null}, safety: array<string, string|null>, warningImages: array<array{id: int, url: string, name: string}>, seal: ProductSeal, images: array<array{id: int, url: string, name: string}>, documents: array<array{id: int, type: string, title: string|null, kind: string, size: int, url: string}>, importer: array<string, string|null>, locale: string, checkUrl: string, reportUrl: string, checkable: bool, turnstileSiteKey: string|null, otherVersions: array<array{label: string, ean: string|null, url: string}>}
     */
    protected function toPageArray(Product $product): array
    {
        /**
         * The template and the papers come along because the seal is read
         * partly from the completeness score, which is scored against both.
         */
        $product->load(['brand', 'template', 'documents', 'organization', 'translations']);

        return [
            'product' => [
                'uuid' => $product->uuid,
                'name' => $product->name,
                /**
                 * Which version the packet is, so a buyer holding the 2024
                 * box knows the papers below are the 2024 box's.
                 */
                'versionLabel' => $product->version_label,
                'brand' => $product->brand?->name,
                'brandLogoUrl' => $product->brand?->logo_path === null ? null : route('products.public.brand-logo', [
                    'product' => $product->uuid,
                    'v' => substr(md5($product->brand->logo_path), 0, 8),
                ]),
                'ean' => $product->ean,
                'internal_article_number' => $product->internal_article_number,
            ],
            /**
             * What the reader needs to use the article safely. Printed on
             * the packet already, and repeated here because a packet gets
             * thrown away and a warning should not go with it.
             *
             * In the reader's language where the product has it, and in
             * the language it was written in where it does not.
             */
            'safety' => [
                'age_grading' => $product->age_grading,
                ...$product->safetyTextsFor(App::getLocale()),
            ],
            /**
             * The symbols printed beside the warning, shown inside it rather
             * than among the downloads.
             */
            'warningImages' => $this->toImageArray($product, ProductDocumentType::SafetyImage),
            'seal' => $product->seal(),
            'images' => $this->toImageArray($product),
            'documents' => $this->toDocumentArray($product),
            /**
             * Who places the product on the market, as the packet already
             * has to say, with the company details it chose to publish.
             * Only the distributor: who supplies them stays theirs.
             */
            'importer' => $product->organization->toPublicProfile(),
            'locale' => App::getLocale(),
            'checkUrl' => route('products.public.check', ['product' => $product->uuid]),
            'reportUrl' => route('products.public.report', ['product' => $product->uuid]),
            /**
             * Whether the product's packets carry serials at all, so the
             * page only offers to check one when there is one to check.
             * Any version's count: a code typed here may belong to another.
             */
            'checkable' => ProductUnit::query()->whereIn('product_id', $this->versionIdsOf($product))->exists(),
            'turnstileSiteKey' => Turnstile::siteKey(),
            'otherVersions' => $this->toOtherVersionArray($product),
        ];
    }

    /**
     * Get the product's other versions, so a buyer whose box does not match
     * this page can find the one that does.
     *
     * Each by its name and barcode -- the barcode is printed on the box, so
     * it is how a buyer tells the versions apart -- and the address of its
     * own page. Nothing else: each version's papers stay on its own page,
     * where they cannot be mistaken for this one's.
     *
     * @return array<array{label: string, ean: string|null, url: string}>
     */
    protected function toOtherVersionArray(Product $product): array
    {
        return $product->otherVersions()
            ->map(fn (Product $version): array => [
                'label' => $version->version_label ?? $version->name,
                'ean' => $version->ean,
                'url' => $version->publicUrl(),
            ])
            ->values()
            ->all();
    }

    /**
     * Find the packet a serial names, among the packets of this product and
     * of its other versions only.
     */
    protected function findUnit(Product $product, string $serial): ?ProductUnit
    {
        $serial = UnitSerial::normalize($serial);

        if ($serial === null) {
            return null;
        }

        return ProductUnit::query()
            ->where('serial', $serial)
            ->whereIn('product_id', $this->versionIdsOf($product))
            ->with('product')
            ->first();
    }

    /**
     * Get the ids of every version of the product, itself included: just
     * its own when it has no other versions.
     *
     * @return list<int>
     */
    protected function versionIdsOf(Product $product): array
    {
        if ($product->product_family_id === null) {
            return [$product->id];
        }

        return array_values(Product::query()
            ->where('product_family_id', $product->product_family_id)
            ->get(['id'])
            ->map(fn (Product $version): int => $version->id)
            ->all());
    }

    /**
     * Get the documents the distributor released to the public page.
     *
     * PDFs, and papers filed as a scan. Pictures of the article and of its
     * warning are left out: they are already shown in the gallery and in
     * the warning.
     *
     * The uploaded filename is never sent: a paper goes by the title it was
     * given, or by its kind, which the page names in the reader's language.
     *
     * @return array<array{id: int, type: string, title: string|null, kind: string, size: int, url: string}>
     */
    protected function toDocumentArray(Product $product): array
    {
        return $product->documents
            ->filter(fn (ProductDocument $document) => $document->is_public
                && $document->previewKind() !== null
                && ! $this->isPublicImage($document)
                && ! $this->isPublicImage($document, ProductDocumentType::SafetyImage))
            ->map(fn (ProductDocument $document) => [
                'id' => $document->id,
                'type' => $document->type->value,
                'title' => filled($document->title) ? $document->title : null,
                'kind' => $document->previewKind()->value,
                'size' => $document->size,
                'url' => route(
                    $document->previewKind() === DocumentPreviewKind::Pdf ? 'products.public.document' : 'products.public.image',
                    ['product' => $product->uuid, 'document' => $document->id],
                ),
            ])
            ->values()
            ->toArray();
    }

    /**
     * Get the pictures the page can show.
     *
     * A picture that the browser cannot draw is no picture at all -- a
     * manual filed under the wrong heading, say -- so it is left out here
     * rather than rendered as a broken frame.
     *
     * @return array<array{id: int, url: string, name: string}>
     */
    protected function toImageArray(Product $product, ProductDocumentType $type = ProductDocumentType::ProductImage): array
    {
        return $product->documents
            ->filter(fn (ProductDocument $document) => $this->isPublicImage($document, $type))
            ->map(fn (ProductDocument $document) => [
                'id' => $document->id,
                'url' => route('products.public.image', [
                    'product' => $product->uuid,
                    'document' => $document->id,
                ]),
                'name' => $document->publicName(),
            ])
            ->values()
            ->toArray();
    }

    /**
     * Determine if a document is a picture of the given kind that may be
     * shown to anyone: one switched on for the public page, like any
     * document.
     */
    protected function isPublicImage(ProductDocument $document, ProductDocumentType $type = ProductDocumentType::ProductImage): bool
    {
        return $document->type === $type
            && $document->is_public
            && $document->previewKind() === DocumentPreviewKind::Image;
    }
}
