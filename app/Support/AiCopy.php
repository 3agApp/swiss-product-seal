<?php

namespace App\Support;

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
 * Works from file to file, never holding a paper in memory, and writes its
 * copies into the workspace it is given; whoever made the workspace clears
 * it. The stored file is never touched. Every path returns something
 * sendable: when the copy cannot be made, or comes out no smaller, the
 * original's path is returned as it was.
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
     * Roughly what GD holds per pixel of a decoded picture, in bytes, with
     * some room for its own bookkeeping.
     */
    private const int BYTES_PER_DECODED_PIXEL = 5;

    /**
     * Get the path of a lighter copy of a PDF, or of the PDF itself.
     *
     * @param  int  $timeout  how long Ghostscript may take, in seconds; less than one leaves the PDF as it is
     */
    public static function pdf(string $path, string $workspace, int $timeout = self::PDF_TIMEOUT_SECONDS): string
    {
        if ($timeout < 1) {
            return $path;
        }

        $output = $workspace.'/'.Str::random(20).'.pdf';

        try {
            $result = Process::timeout($timeout)->run([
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
                $path,
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return $path;
        }

        /**
         * Ghostscript drops a page it cannot draw and carries on, so a clean
         * exit is not enough: a copy missing pages would have the model miss
         * what was on them.
         */
        if ($result->failed()
            || str_contains($result->output().$result->errorOutput(), 'Could not draw this page')
            || ! is_file($output)) {
            return $path;
        }

        return self::smaller($output, $path);
    }

    /**
     * Get the path and MIME type of a lighter copy of a picture, as a JPEG,
     * or of the picture itself.
     *
     * @return array{0: string, 1: string}
     */
    public static function image(string $path, string $mimeType, string $workspace): array
    {
        $size = @getimagesize($path);

        /**
         * A picture is decoded in full before it can be made smaller, at a
         * few bytes a pixel whatever its file size: a ten-megabyte PNG may
         * be a hundred megapixels. Running out of memory is fatal rather
         * than an exception, so one that would not fit is sent as it is.
         */
        if ($size === false || ! self::canDecode($size[0] * $size[1])) {
            return [$path, $mimeType];
        }

        $image = @imagecreatefromstring((string) file_get_contents($path));

        if ($image === false) {
            return [$path, $mimeType];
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
        unset($image);

        $output = $workspace.'/'.Str::random(20).'.jpg';
        $written = imagejpeg($canvas, $output, self::IMAGE_QUALITY);
        unset($canvas);

        if (! $written) {
            return [$path, $mimeType];
        }

        $chosen = self::smaller($output, $path);

        return [$chosen, $chosen === $output ? 'image/jpeg' : $mimeType];
    }

    /**
     * Determine if a picture of this many pixels can be decoded, together
     * with the copy drawn from it, in well under the memory still free.
     */
    private static function canDecode(int $pixels): bool
    {
        $needed = ($pixels + self::IMAGE_LONGEST_SIDE ** 2) * self::BYTES_PER_DECODED_PIXEL;
        $limit = self::memoryLimit();

        if ($limit === null) {
            return true;
        }

        /**
         * Measured as PHP's own reserve from the system, which is what the
         * limit is checked against, not the smaller share in use right now.
         */
        return $needed < ($limit - memory_get_usage(true)) / 2;
    }

    /**
     * Get PHP's memory limit in bytes, or null when there is none.
     */
    private static function memoryLimit(): ?int
    {
        $setting = trim((string) ini_get('memory_limit'));

        if ($setting === '' || $setting === '-1') {
            return null;
        }

        $value = (int) $setting;

        return match (strtolower(substr($setting, -1))) {
            'g' => $value * 1024 ** 3,
            'm' => $value * 1024 ** 2,
            'k' => $value * 1024,
            default => $value,
        };
    }

    /**
     * Get whichever of the copy and the original is smaller, preferring the
     * original when the copy came out empty or no lighter.
     */
    private static function smaller(string $copy, string $original): string
    {
        $copySize = (int) @filesize($copy);

        return $copySize > 0 && $copySize < (int) @filesize($original) ? $copy : $original;
    }
}
