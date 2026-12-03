<?php

namespace App\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Throwable;

/**
 * A lighter copy of a paper, made only to be read by an AI provider.
 *
 * A provider takes a request of around twenty megabytes, and scanned test
 * reports and certificates are mostly pictures at print resolution, so sent
 * as stored only a handful fit in one check. Re-saved at screen resolution
 * they are a fraction of the size and still plainly readable.
 *
 * The stored file is never touched. Every path returns something sendable:
 * when the copy cannot be made, or comes out no smaller, the original bytes
 * are returned as they were.
 */
class AiCopy
{
    /**
     * How long Ghostscript may spend on one PDF, in seconds.
     */
    public const int PDF_TIMEOUT_SECONDS = 60;

    /**
     * The resolution pictures inside a PDF are brought down to, in dpi.
     *
     * Enough for the small print on a scanned report. Line art and text
     * scanned in black and white keep twice this, where the fine strokes are.
     * Anything above it is brought down, not only pictures half as fine
     * again as Ghostscript would by itself: on real reports that is the
     * difference between a third off and a fifth.
     */
    private const int PDF_IMAGE_DPI = 150;

    /**
     * The longest side, in pixels, a photo is brought down to.
     */
    private const int IMAGE_LONGEST_SIDE = 2000;

    /**
     * The JPEG quality a photo is re-saved at.
     */
    private const int IMAGE_QUALITY = 82;

    /**
     * Get a lighter copy of a PDF, or the PDF itself.
     */
    public static function pdf(string $bytes): string
    {
        $workspace = sys_get_temp_dir().'/ai-copy-'.Str::random(20);

        try {
            File::ensureDirectoryExists($workspace);

            $input = $workspace.'/in.pdf';
            $output = $workspace.'/out.pdf';

            file_put_contents($input, $bytes);

            $result = Process::timeout(self::PDF_TIMEOUT_SECONDS)->run([
                Watermark::ghostscript(),
                '-dSAFER',
                '-dBATCH',
                '-dNOPAUSE',
                '-dQUIET',
                '-sDEVICE=pdfwrite',
                '-dCompatibilityLevel=1.5',
                '-dPDFSETTINGS=/ebook',
                '-dDownsampleColorImages=true',
                '-dDownsampleGrayImages=true',
                '-dDownsampleMonoImages=true',
                '-dColorImageResolution='.self::PDF_IMAGE_DPI,
                '-dGrayImageResolution='.self::PDF_IMAGE_DPI,
                '-dMonoImageResolution='.(self::PDF_IMAGE_DPI * 2),
                '-dColorImageDownsampleThreshold=1.0',
                '-dGrayImageDownsampleThreshold=1.0',
                '-dMonoImageDownsampleThreshold=1.0',
                '-dDetectDuplicateImages=true',
                '-sOutputFile='.$output,
                $input,
            ]);

            /**
             * Ghostscript drops a page it cannot draw and carries on, so a
             * clean exit is not enough: a copy missing pages would have the
             * model miss what was on them.
             */
            if ($result->failed()
                || str_contains($result->output().$result->errorOutput(), 'Could not draw this page')
                || ! is_file($output)) {
                return $bytes;
            }

            $copy = (string) file_get_contents($output);

            return $copy !== '' && strlen($copy) < strlen($bytes) ? $copy : $bytes;
        } catch (Throwable $exception) {
            report($exception);

            return $bytes;
        } finally {
            File::deleteDirectory($workspace);
        }
    }

    /**
     * Get a lighter copy of a picture as a JPEG, or the picture itself.
     *
     * @return array{0: string, 1: string} the bytes and their MIME type
     */
    public static function image(string $bytes, string $mimeType): array
    {
        $image = @imagecreatefromstring($bytes);

        if ($image === false) {
            return [$bytes, $mimeType];
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, self::IMAGE_LONGEST_SIDE / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        /**
         * Drawn onto white, so a transparent PNG -- a label's artwork, say --
         * does not turn black once it has no alpha channel.
         */
        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        ob_start();
        imagejpeg($canvas, null, self::IMAGE_QUALITY);
        $copy = (string) ob_get_clean();

        return $copy !== '' && strlen($copy) < strlen($bytes) ? [$copy, 'image/jpeg'] : [$bytes, $mimeType];
    }
}
