<?php

use App\Support\AiCopy;
use Illuminate\Support\Facades\Process;

test('a scanned PDF is sent as a much lighter copy that still reads as a PDF', function () {
    $scan = scannedPdf();

    $copy = AiCopy::pdf($scan);

    expect(strlen($copy))->toBeLessThan(intdiv(strlen($scan), 4))
        ->and($copy)->toStartWith('%PDF-');

    $file = tempnam(sys_get_temp_dir(), 'ai-copy-test');
    file_put_contents($file, $copy);

    /** Ghostscript can still open it, and it still has its one page. */
    $pages = Process::run(['gs', '-q', '-dNODISPLAY', '-dNOSAFER', '-c', "({$file}) (r) file runpdfbegin pdfpagecount = quit"]);
    unlink($file);

    expect(trim($pages->output()))->toBe('1');
});

test('a file Ghostscript cannot read is sent as it was', function () {
    expect(AiCopy::pdf('not really a PDF'))->toBe('not really a PDF');
});

test('a large photo is brought down to screen size as a JPEG', function () {
    $photo = imagecreatetruecolor(3000, 1500);

    for ($x = 0; $x < 3000; $x += 10) {
        imagefilledrectangle($photo, $x, 0, $x + 9, 1499, (int) imagecolorallocate($photo, $x % 255, (int) ($x / 12) % 255, 128));
    }

    ob_start();
    imagepng($photo, null, 0);
    $png = (string) ob_get_clean();

    [$copy, $mimeType] = AiCopy::image($png, 'image/png');
    $size = getimagesizefromstring($copy);

    expect($mimeType)->toBe('image/jpeg')
        ->and(strlen($copy))->toBeLessThan(strlen($png))
        ->and($size[0])->toBe(2000)
        ->and($size[1])->toBe(1000);
});

test('a picture that is not one is sent as it was', function () {
    expect(AiCopy::image('not really a picture', 'image/png'))->toBe(['not really a picture', 'image/png']);
});
