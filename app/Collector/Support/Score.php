<?php

namespace App\Collector\Support;

/**
 * Converts source scores to the site's format, always from the winner's side:
 * game score "6:4,3:6,10:8", set score "2:1".
 */
final class Score
{
    /**
     * @param array<array{0:int,1:int}> $sets games per set from side A's point of view
     * @return array{winnerIsA: bool, set: string, games: string}|null null when the score is unusable
     */
    public static function fromSets(array $sets, ?bool $aWon = null): ?array
    {
        $sets = array_values(array_filter($sets, fn ($s) => ! ($s[0] === 0 && $s[1] === 0)));
        if (! $sets) {
            return null;
        }
        $a = $b = 0;
        foreach ($sets as [$x, $y]) {
            if ($x === $y) {
                return null;
            }
            $x > $y ? $a++ : $b++;
        }
        if ($aWon === null) {
            if ($a === $b) {
                return null;
            }
            $aWon = $a > $b;
        }
        $games = array_map(fn ($s) => $aWon ? "{$s[0]}:{$s[1]}" : "{$s[1]}:{$s[0]}", $sets);
        return [
            'winnerIsA' => $aWon,
            'set' => $aWon ? "{$a}:{$b}" : "{$b}:{$a}",
            'games' => implode(',', $games),
        ];
    }

    /**
     * Parses text like "6-4 1-6 8-10", "6:4, 7:6(5)", "6-4 4-6 (10-5)".
     * Tiebreak points in brackets after a set are dropped; a bracketed set on its own is a match tiebreak.
     *
     * @return array<array{0:int,1:int}>|null null for walkovers, retirements and unreadable text
     */
    public static function parseSets(string $text): ?array
    {
        $t = mb_strtolower(trim($text));
        if ($t === '' || preg_match('/\b(wo|w\.o\.|w\/o|ret|retired|pred|predaja|def)\b/u', $t)) {
            return null;
        }
        // "7-6(5)" -> "7-6"
        $t = preg_replace('/(\d+)\s*[-:]\s*(\d+)\s*\(\d+\)/', '$1-$2', $t);
        // "(10-5)" -> "10-5"
        $t = preg_replace('/\(\s*(\d+)\s*[-:]\s*(\d+)\s*\)/', '$1-$2', $t);
        if (! preg_match_all('/(\d{1,2})\s*[-:]\s*(\d{1,2})/', $t, $m, PREG_SET_ORDER)) {
            return null;
        }
        return array_map(fn ($x) => [(int) $x[1], (int) $x[2]], $m);
    }

    /**
     * True when every set is a finished regular set (6-x by 2, 7-5, 7-6) or a match tiebreak (10+ by 2)
     * as the last set. Used for pro results, where an unfinished set means a retirement.
     *
     * @param array<array{0:int,1:int}> $sets
     */
    public static function isComplete(array $sets): bool
    {
        if (! $sets) {
            return false;
        }
        foreach ($sets as $i => [$a, $b]) {
            $hi = max($a, $b);
            $lo = min($a, $b);
            $regular = ($hi === 6 && $lo <= 4) || ($hi === 7 && in_array($lo, [5, 6], true)) || ($hi > 7 && $hi - $lo === 2);
            $tiebreak = $i === count($sets) - 1 && $i > 0 && $hi >= 10 && $hi - $lo >= 2;
            if (! $regular && ! $tiebreak) {
                return false;
            }
        }
        return true;
    }

    /**
     * Score text read by OCR, where the spaces between sets can be lost: "6:06:1" = 6:0 6:1,
     * "4:66:110:8" = 4:6 6:1 10:8. Every way of splitting the digits is tried; the result is used only
     * when exactly one reading is a finished tennis score (see isComplete). Otherwise null.
     *
     * @return array<array{0:int,1:int}>|null
     */
    public static function parseOcr(string $text): ?array
    {
        $t = preg_replace('/[^0-9:]/', '', str_replace([';', '.'], ':', $text));
        if ($t === '' || substr_count($t, ':') < 1 || substr_count($t, ':') > 3) {
            return null;
        }
        $parts = explode(':', $t);
        $readings = [];
        self::splitParts($parts, 1, [(string) $parts[0]], $readings);
        $valid = [];
        foreach ($readings as $r) {
            if (count($r) % 2 !== 0) {
                continue;
            }
            $sets = [];
            for ($i = 0; $i < count($r); $i += 2) {
                if ($r[$i] === '' || $r[$i + 1] === '' || strlen($r[$i]) > 2 || strlen($r[$i + 1]) > 2) {
                    continue 2;
                }
                $sets[] = [(int) $r[$i], (int) $r[$i + 1]];
            }
            if (count($sets) >= 1 && count($sets) <= 3 && self::isComplete($sets)) {
                $valid[json_encode($sets)] = $sets;
            }
        }
        return count($valid) === 1 ? array_values($valid)[0] : null;
    }

    /** Each middle part "06" is the end of one set and the start of the next: try every split. */
    private static function splitParts(array $parts, int $i, array $acc, array &$out): void
    {
        if ($i === count($parts) - 1) {
            $out[] = [...$acc, $parts[$i]];
            return;
        }
        $p = $parts[$i];
        if ($i === 0) {
            self::splitParts($parts, 1, $acc, $out);
            return;
        }
        for ($k = 1; $k < strlen($p); $k++) {
            self::splitParts($parts, $i + 1, [...$acc, substr($p, 0, $k), substr($p, $k)], $out);
        }
    }
}
