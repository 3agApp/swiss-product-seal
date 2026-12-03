<?php

use App\Support\AiCopy;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->workspace = sys_get_temp_dir().'/ai-copy-test-'.uniqid();
    File::ensureDirectoryExists($this->workspace);
});

afterEach(function () {
    File::deleteDirectory($this->workspace);
});

test('a scanned PDF is sent as a much lighter copy that still reads as a PDF', function () {
    $scan = $this->workspace.'/scan.pdf';
    file_put_contents($scan, scannedPdf());

    $copy = AiCopy::pdf($scan, $this->workspace);

    expect($copy)->not->toBe($scan)
        ->and(filesize($copy))->toBeLessThan(intdiv(filesize($scan), 4))
        ->and(file_get_contents($copy, length: 5))->toBe('%PDF-');

    /** Ghostscript can still open it, and it still has its one page. */
    $pages = Process::run(['gs', '-q', '-dNODISPLAY', '-dNOSAFER', '-c', "({$copy}) (r) file runpdfbegin pdfpagecount = quit"]);

    expect(trim($pages->output()))->toBe('1');
});

test('a file Ghostscript cannot read, or no time to read it, leaves the PDF as it was', function () {
    $broken = $this->workspace.'/broken.pdf';
    file_put_contents($broken, 'not really a PDF');

    $scan = $this->workspace.'/scan.pdf';
    file_put_contents($scan, scannedPdf());

    expect(AiCopy::pdf($broken, $this->workspace))->toBe($broken)
        ->and(AiCopy::pdf($scan, $this->workspace, timeout: 0))->toBe($scan);
});

test('a large photo is brought down to screen size as a JPEG', function () {
    $photo = imagecreatetruecolor(3000, 1500);

    for ($x = 0; $x < 3000; $x += 10) {
        imagefilledrectangle($photo, $x, 0, $x + 9, 1499, (int) imagecolorallocate($photo, $x % 255, (int) ($x / 12) % 255, 128));
    }

    $png = $this->workspace.'/photo.png';
    imagepng($photo, $png, 0);

    [$copy, $mimeType] = AiCopy::image($png, 'image/png', $this->workspace);
    $size = getimagesize($copy);

    expect($mimeType)->toBe('image/jpeg')
        ->and(filesize($copy))->toBeLessThan(filesize($png))
        ->and($size[0])->toBe(2000)
        ->and($size[1])->toBe(1000);
});

test('a picture that is not one is sent as it was', function () {
    $fake = $this->workspace.'/fake.png';
    file_put_contents($fake, 'not really a picture');

    expect(AiCopy::image($fake, 'image/png', $this->workspace))->toBe([$fake, 'image/png']);
});

/**
 * Decoding is a few bytes a pixel whatever the file size, and running out
 * of memory is fatal, so a picture too big to decode safely goes as it is.
 */
test('a picture too big to decode in the memory left is sent as it was', function () {
    $photo = imagecreatetruecolor(3000, 3000);
    $png = $this->workspace.'/huge.png';
    imagepng($photo, $png);
    unset($photo);

    /** PHP refuses a limit below what it has already reserved from the system. */
    $limit = ini_get('memory_limit');
    ini_set('memory_limit', (string) (memory_get_usage(true) + 16 * 1024 * 1024));

    try {
        $result = AiCopy::image($png, 'image/png', $this->workspace);
    } finally {
        ini_set('memory_limit', $limit);
    }

    expect($result)->toBe([$png, 'image/png']);
});
