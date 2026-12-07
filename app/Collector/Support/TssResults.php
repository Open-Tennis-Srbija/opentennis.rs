<?php

namespace App\Collector\Support;

/**
 * Parses result sheets printed by the Serbian federation's tournament software (used by the
 * regional federations). Each page has a header and a list of matches:
 *
 *   VTS-10 OP Sente-ZELENI                                          Kolo: 1
 *   Datum      Grad, klub     Kategorija     Konkurencija    Vrhovni sudija
 *   05.09.2026. Senta 1903    III B          10s Zeleni      Eroš Bence
 *                Meč                 Rezultat           Pobednik
 *         Mihajlo Radovanović (SPA)
 *    1.          vs                  6-1          Mihajlo Radovanović (SPA)
 *         Nikola Torbica (SPA)
 *
 * The score is written from the first player's side; the winner is named explicitly.
 */
final class TssResults
{
    /**
     * @return array<array{title: string, date: string, club: ?string, category: ?string, a: string[], b: string[], winnerIsA: bool, score: string}>
     */
    public static function parse(string $text): array
    {
        $out = [];
        foreach (preg_split('/\f/', $text) as $page) {
            $lines = explode("\n", $page);
            $title = null;
            $date = null;
            $club = null;
            $category = null;
            foreach ($lines as $i => $line) {
                if (! $title && preg_match('/^\s*(\S.*?)\s{2,}Kolo:/u', $line, $m)) {
                    $title = trim($m[1]);
                }
                if (! $date && preg_match('/^\s*(\d{2})\.(\d{2})\.(\d{4})\.?\s{2,}(.*)$/u', $line, $m)) {
                    $date = "{$m[3]}-{$m[2]}-{$m[1]}";
                    $cols = preg_split('/\s{2,}/u', trim($m[4]));
                    $club = $cols[0] ?? null;
                    $category = trim(($cols[2] ?? '') . ' ' . ($cols[1] ?? ''));
                }
                if (! preg_match('/^\s*\d+\.\s+vs\s+(.+?)\s{2,}(\S.*?)\s*$/u', $line, $m)) {
                    continue;
                }
                if (! $title || ! $date) {
                    continue;
                }
                $a = self::prev($lines, $i);
                $b = self::next($lines, $i);
                if (! $a || ! $b) {
                    continue;
                }
                $winner = self::names($m[2]);
                $sideA = self::names($a);
                $sideB = self::names($b);
                $winnerIsA = Names::key(implode(' ', $winner)) === Names::key(implode(' ', $sideA));
                $winnerIsB = Names::key(implode(' ', $winner)) === Names::key(implode(' ', $sideB));
                if ($winnerIsA === $winnerIsB) {
                    continue;
                }
                $out[] = ['title' => $title, 'date' => $date, 'club' => $club, 'category' => $category,
                    'a' => $sideA, 'b' => $sideB, 'winnerIsA' => $winnerIsA, 'score' => trim($m[1])];
            }
        }
        return $out;
    }

    /** "Mihajlo Radovanović (SPA)" -> ["Mihajlo Radovanović"]; doubles "A (X) / B (Y)" -> two names. */
    private static function names(string $s): array
    {
        $s = preg_replace('/\([^)]*\)/u', '', $s);
        return array_values(array_filter(array_map('trim', preg_split('#\s*/\s*#u', $s))));
    }

    private static function prev(array $lines, int $i): ?string
    {
        for ($k = $i - 1; $k >= max(0, $i - 2); $k--) {
            if (trim($lines[$k]) !== '') {
                return trim($lines[$k]);
            }
        }
        return null;
    }

    private static function next(array $lines, int $i): ?string
    {
        for ($k = $i + 1; $k <= $i + 2 && isset($lines[$k]); $k++) {
            if (trim($lines[$k]) !== '') {
                return trim($lines[$k]);
            }
        }
        return null;
    }
}
