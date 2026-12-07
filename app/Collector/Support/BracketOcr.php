<?php

namespace App\Collector\Support;

/**
 * Rebuilds knockout matches from the OCR lines of a draw picture: one column per round, each winner
 * printed with the score under the name, between the two players of the previous round. Names are
 * matched to the tournament's own player list (the "Status" document), which has the exact spelling,
 * so small OCR slips ("Strahinia" for "Strahinja") never create new players.
 */
final class BracketOcr
{
    /**
     * @param array<array{text: string, x: int, y: int, w: int, h: int}> $lines OCR lines of one page
     * @param string[] $players exact names from the player list
     * @return array{matches: array<array{winner: string, loser: string, sets: array, round: int}>, problems: string[]}
     */
    public static function matches(array $lines, array $players): array
    {
        $entries = [];
        $scores = [];
        $top = 0;
        foreach ($lines as $l) {
            if (preg_match('/finala|^Finale$|^Pobednik$/iu', trim($l['text']))) {
                $top = max($top, $l['y'] + $l['h']); // round headers; the draw starts below them
            }
        }
        foreach ($lines as $l) {
            $t = trim($l['text']);
            if ($l['y'] <= $top || $t === '') {
                continue;
            }
            if (preg_match('/^(WO|W\.O\.?)$/i', $t) || preg_match('/^[\d:;.\s]+$/', $t)) {
                $scores[] = $l + ['wo' => (bool) preg_match('/^W/i', $t)];
            } elseif (preg_match('/\p{L}{2,}/u', $t)) {
                $entries[] = $l + ['name' => self::cleanName($t), 'bye' => (bool) preg_match('/\bBYE\b/i', $t)];
            }
        }
        if (! $entries) {
            return ['matches' => [], 'problems' => []];
        }

        // Round columns from the entries' left edges.
        $xs = array_column($entries, 'x');
        sort($xs);
        $gap = max(60, (int) ((max($xs) - min($xs)) / 12));
        $cols = [];
        foreach ($xs as $x) {
            if (! $cols || $x - end($cols) > $gap) {
                $cols[] = $x;
            }
        }
        $colOf = function (int $x) use ($cols): int {
            $best = 0;
            foreach ($cols as $i => $c) {
                if (abs($x - $c) < abs($x - $cols[$best])) {
                    $best = $i;
                }
            }
            return $best;
        };
        foreach ($entries as &$e) {
            $e['col'] = $colOf($e['x']);
            $e['score'] = null;
        }
        unset($e);

        // A score belongs to the nearest name just above it in the same column.
        foreach ($scores as $s) {
            $best = null;
            foreach ($entries as $i => $e) {
                $dy = $s['y'] - $e['y'];
                if ($e['col'] === $colOf($s['x']) && $dy > 0 && $dy < 4 * max(1, $e['h']) && ($best === null || $dy < $s['y'] - $entries[$best]['y'])) {
                    $best = $i;
                }
            }
            if ($best !== null) {
                $entries[$best]['score'] = $s;
            }
        }

        $matches = [];
        $problems = [];
        foreach ($entries as $e) {
            if ($e['col'] === 0 || ! $e['score'] || $e['bye']) {
                continue;
            }
            $above = $below = null;
            foreach ($entries as $f) {
                if ($f['col'] !== $e['col'] - 1) {
                    continue;
                }
                if ($f['y'] < $e['y'] && (! $above || $f['y'] > $above['y'])) {
                    $above = $f;
                }
                if ($f['y'] > $e['y'] && (! $below || $f['y'] < $below['y'])) {
                    $below = $f;
                }
            }
            if (! $above || ! $below || $above['bye'] || $below['bye'] || $e['score']['wo']) {
                continue; // first-round bye or walkover: no match was played
            }
            $a = self::player($above['name'], $players);
            $b = self::player($below['name'], $players);
            $winner = self::player($e['name'], $players);
            if ((! $winner || ! in_array($winner, [$a, $b], true)) && $a && $b) {
                $winner = self::closerOf($e['name'], $a, $b); // garbled winner line: it is one of the two
            }
            $sets = Score::parseOcr($e['score']['text']);
            if (! $winner || ! $a || ! $b || $a === $b || ! in_array($winner, [$a, $b], true) || ! $sets) {
                $problems[] = trim($above['name'] . ' – ' . $below['name'] . ' ' . $e['score']['text']);
                continue;
            }
            $matches[] = ['winner' => $winner, 'loser' => $winner === $a ? $b : $a, 'sets' => $sets, 'round' => $e['col']];
        }
        return ['matches' => $matches, 'problems' => $problems];
    }

    /** "12 Strahinja Perić (PAR)" -> "Strahinja Perić" */
    private static function cleanName(string $t): string
    {
        $t = preg_replace('/[\(\{\[].*$/u', '', $t);    // club code ("(AGR)", OCR'd "{AGR)") and anything after it
        $t = preg_replace('/\s+[A-ZČĆŠŽĐ0-9]{2,4}\)?\s*$/u', '', $t); // club code whose "(" was not read
        $t = preg_replace('/^[\s\d.|_\-]+/u', '', $t);  // draw position
        $t = preg_replace('/[|_]+/u', ' ', $t);
        return trim(preg_replace('/\s+/u', ' ', $t));
    }

    /** The player-list name this OCR text means, or null when no single name is close enough. */
    private static function player(string $ocr, array $players): ?string
    {
        $key = Names::key($ocr);
        if ($key === '') {
            return null;
        }
        $best = null;
        $bestDist = PHP_INT_MAX;
        $tie = false;
        foreach ($players as $p) {
            $d = levenshtein($key, Names::key($p));
            if ($d < $bestDist) {
                [$best, $bestDist, $tie] = [$p, $d, false];
            } elseif ($d === $bestDist) {
                $tie = true;
            }
        }
        $allowed = max(2, (int) floor(strlen($key) * 0.15));
        if ($best !== null && ! $tie && $bestDist <= $allowed) {
            return $best;
        }
        // OCR kept only part of the name ("Baričak" for "Filip Baričak"): accept it when exactly one
        // player on the list has that surname or contains that text.
        if (strlen($key) >= 4) {
            $hits = array_values(array_filter($players, function ($p) use ($key) {
                $pk = Names::key($p);
                $words = explode(' ', $pk);
                // whole surname, a contained part, or a cut-off ending ("Lena Khi" for "Lena Khalil")
                return end($words) === $key || str_contains($pk, $key) || (strlen($key) >= 5 && str_starts_with($pk, $key));
            }));
            if (count($hits) === 1) {
                return $hits[0];
            }
        }
        return null;
    }

    /** Which of the two players a garbled winner line means, when one is clearly closer. */
    private static function closerOf(string $ocr, string $a, string $b): ?string
    {
        $k = Names::key($ocr);
        if (strlen($k) < 3) {
            return null;
        }
        similar_text($k, Names::key($a), $pa);
        similar_text($k, Names::key($b), $pb);
        if (max($pa, $pb) >= 55 && abs($pa - $pb) >= 20) {
            return $pa > $pb ? $a : $b;
        }
        return null;
    }
}
