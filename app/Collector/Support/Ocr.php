<?php

namespace App\Collector\Support;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Reads text from PDFs whose pages are pictures (draws generated as images, e.g. by the Belgrade federation).
 * Needs `pdfimages` (poppler-utils), `tesseract` with the Serbian Latin language (tesseract-ocr-srp-latn)
 * and PHP's GD extension. Bracket lines are erased before OCR, because text printed on a line is misread.
 */
final class Ocr
{
    /** Why OCR can't run here, or null when everything is installed. */
    public static function missing(): ?string
    {
        $finder = new ExecutableFinder();
        if (! $finder->find('pdfimages')) {
            return 'pdfimages (poppler-utils)';
        }
        if (! $finder->find('tesseract')) {
            return 'tesseract (tesseract-ocr)';
        }
        if (! function_exists('imagecreatefromjpeg')) {
            return 'PHP GD';
        }
        $p = new Process([$finder->find('tesseract'), '--list-langs'], null, self::env());
        $p->run();
        if (! str_contains($p->getOutput() . $p->getErrorOutput(), 'srp_latn')) {
            return 'tesseract-ocr-srp-latn';
        }
        return null;
    }

    /**
     * OCR every page picture of a PDF file.
     *
     * @return array<array<array{text: string, x: int, y: int, w: int, h: int}>> lines per page, top to bottom
     */
    public static function pdfLines(string $pdfPath): array
    {
        $dir = sys_get_temp_dir() . '/ocr-' . bin2hex(random_bytes(6));
        @mkdir($dir);
        try {
            (new Process(['pdfimages', '-j', '-png', $pdfPath, $dir . '/img']))->run();
            $pages = [];
            foreach (glob($dir . '/img-*') ?: [] as $file) {
                $clean = self::eraseLines($file, $dir . '/clean-' . basename($file) . '.png');
                if ($clean) {
                    $pages[] = self::tesseractLines($clean);
                }
            }
            return $pages;
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }

    /** Erases long horizontal and vertical strokes (bracket lines), doubles the size, saves a grayscale PNG. */
    private static function eraseLines(string $in, string $out): ?string
    {
        $im = @imagecreatefromstring((string) file_get_contents($in));
        if (! $im) {
            return null;
        }
        $w = imagesx($im);
        $h = imagesy($im);
        $dark = [];
        for ($y = 0; $y < $h; $y++) {
            $row = '';
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($im, $x, $y);
                $row .= ((($c >> 16) & 0xFF) + (($c >> 8) & 0xFF) + ($c & 0xFF)) < 420 ? '1' : '0';
            }
            $dark[$y] = $row;
        }
        $minRun = max(30, (int) ($w / 55)); // longer than any letter
        $white = imagecolorallocate($im, 255, 255, 255);
        foreach ($dark as $y => $row) {
            if (preg_match_all('/1{' . $minRun . ',}/', $row, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[0] as [$run, $x0]) {
                    imageline($im, $x0, $y, $x0 + strlen($run) - 1, $y, $white);
                }
            }
        }
        for ($x = 0; $x < $w; $x++) {
            $col = '';
            for ($y = 0; $y < $h; $y++) {
                $col .= $dark[$y][$x];
            }
            if (preg_match_all('/1{' . $minRun . ',}/', $col, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[0] as [$run, $y0]) {
                    imageline($im, $x, $y0, $x, $y0 + strlen($run) - 1, $white);
                }
            }
        }
        imagefilter($im, IMG_FILTER_GRAYSCALE);
        $big = imagescale($im, $w * 2, $h * 2, IMG_BICUBIC);
        imagepng($big ?: $im, $out);
        return $out;
    }

    /** @return array<array{text: string, x: int, y: int, w: int, h: int}> */
    private static function tesseractLines(string $png): array
    {
        $p = new Process(['tesseract', $png, 'stdout', '-l', 'srp_latn', '--psm', '11', '-c', 'tessedit_create_tsv=1'], null, self::env());
        $p->setTimeout(180);
        $p->run();
        $groups = [];
        foreach (explode("\n", $p->getOutput()) as $i => $line) {
            $f = explode("\t", $line);
            if ($i === 0 || count($f) < 12 || $f[0] !== '5' || trim($f[11]) === '') {
                continue;
            }
            $key = $f[2] . '-' . $f[3] . '-' . $f[4];
            $groups[$key][] = ['t' => trim($f[11]), 'x' => (int) $f[6], 'y' => (int) $f[7], 'w' => (int) $f[8], 'h' => (int) $f[9]];
        }
        $lines = [];
        foreach ($groups as $words) {
            $x = min(array_column($words, 'x'));
            $y = min(array_column($words, 'y'));
            $r = max(array_map(fn ($w) => $w['x'] + $w['w'], $words));
            $b = max(array_map(fn ($w) => $w['y'] + $w['h'], $words));
            $lines[] = ['text' => implode(' ', array_column($words, 't')), 'x' => $x, 'y' => $y, 'w' => $r - $x, 'h' => $b - $y];
        }
        usort($lines, fn ($a, $b) => [$a['y'], $a['x']] <=> [$b['y'], $b['x']]);
        return $lines;
    }

    /** Optional custom language folder (config collector.ocr.tessdata), e.g. when the system package can't be installed. */
    private static function env(): ?array
    {
        $dir = config('collector.ocr.tessdata');
        return $dir ? ['TESSDATA_PREFIX' => $dir] : null;
    }
}
