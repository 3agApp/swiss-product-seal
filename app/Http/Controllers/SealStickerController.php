<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use Barryvdh\DomPDF\Facade\Pdf;
use Dompdf\Adapter\CPDF;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Sheets of the round seal sticker: the Swiss Product Seal itself, with
 * nothing of any one product on it, for sticking beside a product's own
 * label.
 */
class SealStickerController extends Controller
{
    /**
     * Show the page sheets of seals are printed from.
     */
    public function index(Organization $currentOrganization): InertiaResponse
    {
        Gate::authorize('printSealStickers', $currentOrganization);

        return Inertia::render('seal-stickers/index', [
            'sizes' => self::sizes(),
            'maxSheets' => (int) config('labels.max_seal_sheets'),
        ]);
    }

    /**
     * Hand over sheets of seals as a PDF, shown in the browser so the page
     * that asked for it can send it straight to the printer.
     */
    public function pdf(Request $request, Organization $currentOrganization): Response
    {
        Gate::authorize('printSealStickers', $currentOrganization);

        $sheetsBySize = config('labels.seal_sheets');

        $validated = $request->validate([
            'sheets' => ['sometimes', 'integer', 'min:1', 'max:'.config('labels.max_seal_sheets')],
            'size' => ['sometimes', 'integer', Rule::in(array_keys($sheetsBySize))],
        ]);

        $size = (int) ($validated['size'] ?? array_key_first($sheetsBySize));

        $pdf = Pdf::loadView('seal-stickers', [
            'grid' => $sheetsBySize[$size],
            'sheets' => (int) ($validated['sheets'] ?? 1),
            'seal' => public_path('brand/siegel_farbig_hell.png'),
        ])->setPaper('a4');

        $pdf->render();

        /**
         * Ask the printer for actual size. Browsers otherwise tend to fit a
         * PDF to the printable area, which shrinks the seals off the sheet's
         * die-cut circles.
         */
        $canvas = $pdf->getDomPDF()->getCanvas();

        if ($canvas instanceof CPDF) {
            $canvas->get_cpdf()->setPreferences(['PrintScaling' => 'None']);
        }

        return $pdf->stream("swiss-product-seal-stickers-{$size}mm.pdf");
    }

    /**
     * The sizes of seal sticker on offer, the default first, each with how
     * many seals one of its sheets carries.
     *
     * @return list<array{diameter: int, perSheet: int}>
     */
    public static function sizes(): array
    {
        /** @var array<int, array{columns: int, rows: int}> $sheetsBySize */
        $sheetsBySize = config('labels.seal_sheets');

        $sizes = [];

        foreach ($sheetsBySize as $diameter => $grid) {
            $sizes[] = [
                'diameter' => $diameter,
                'perSheet' => $grid['columns'] * $grid['rows'],
            ];
        }

        return $sizes;
    }
}
