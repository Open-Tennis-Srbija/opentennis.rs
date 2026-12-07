<?php

namespace App\Collector\Support;

use App\Collector\Http\Fetcher;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/** Text from PDFs via pdftotext (poppler-utils). */
final class Pdf
{
    public static function available(): bool
    {
        return (bool) (new ExecutableFinder())->find('pdftotext');
    }

    /** Downloads a PDF and returns its text in layout mode ('' when it has no text layer). */
    public static function text(Fetcher $http, string $url): string
    {
        $bin = (new ExecutableFinder())->find('pdftotext');
        if (! $bin) {
            return '';
        }
        $res = $http->get($url);
        if (! $res->successful() || ! str_starts_with($res->body(), '%PDF')) {
            return '';
        }
        $tmp = tempnam(sys_get_temp_dir(), 'col');
        file_put_contents($tmp, $res->body());
        $p = new Process([$bin, '-layout', $tmp, '-']);
        $p->run();
        @unlink($tmp);
        return $p->isSuccessful() ? $p->getOutput() : '';
    }
}
