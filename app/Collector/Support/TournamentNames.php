<?php

namespace App\Collector\Support;

/**
 * Tournament and league names, always "Series, location, year":
 *   pro circuits   "ITF W50 Heraklion 2026", "ITF M15 Pirot 2026", "ITF MT400 Pančevo 2026",
 *                  "ATP Challenger Plovdiv 2026", "WTA 125 Angers 2026", "ATP 250 Beograd 2026", "UTR Pro 3 2026"
 *   domestic       "OP Beograda U12 M 2026", "Teniseri.com Milina Liga C2 2026",
 *                  "GM Open Gornji Milanovac 2026" (the event's own name is its series; the town is added when missing)
 * Week numbers of pro events ("Heraklion 13") are dropped; dates tell those weeks apart.
 * Applying a rule to a name it already produced gives the same name back.
 */
final class TournamentNames
{
    private const SLAMS = ['australian open', 'roland garros', 'french open', 'wimbledon', 'us open'];

    /** Events whose own name is kept (team events, finals, exhibitions). */
    private const KEEP = ['davis cup', 'billie jean king cup', 'united cup', 'laver cup', 'hopman cup', 'olympic', 'atp finals',
        'wta finals', 'next gen', 'elite trophy', 'bundesliga', 'league', 'liga', 'six kings', 'world tennis league', 'exhibition', 'kooyong', 'hurlingham'];

    /** Words written in capitals on purpose (not shouting). */
    private const ACRONYMS = ['OP', 'TK', 'TC', 'TA', 'ITF', 'ATP', 'WTA', 'UTR', 'TSS', 'VTS', 'TSV', 'TVS', 'VURT', 'OTK', 'SC', 'CC',
        'MK', 'DOO', 'KK', 'SRB', 'BG', 'NS', 'TE', 'M', 'Ž', 'MEŠ'];

    /**
     * The name for an event collected by $source. Sources that know the circuit and level (Tennis Explorer, WTA)
     * build their names with the helpers below; here those are only tidied.
     */
    public static function canonical(string $source, string $name, ?string $town = null, ?int $year = null): string
    {
        $name = Names::eventName($name);
        [$name, $found] = self::takeYear($name);
        $year = $found ?? $year; // the season in the name wins ("Zimska 2025" may start in 2026)

        $name = match ($source) {
            'tenisbg' => self::tenisBeograd($name),
            'teniseri' => self::teniseri($name),
            'tvs' => self::veterans($name, $town),
            'tenniseurope' => self::tennisEurope($name, $town),
            'itfmasters' => self::itfMasters($name, $town),
            'tennisexplorer', 'wta', 'atp', 'tennislive', 'api_tennis', 'tennis_api' => $name,
            default => self::withTown(self::tidy($name), $town),
        };
        return self::compose($name, $year);
    }

    /**
     * The series (tournament_series.name) a name belongs to, like the ones entered by hand:
     * "ITF MT400 Pančevo 2026" -> ITF Masters, "ITF M25 Beograd 2025" -> ITF World Tennis Tour.
     */
    public static function series(string $name): ?string
    {
        return match (true) {
            (bool) preg_match('/^ITF MT\d+\b/u', $name) => 'ITF Masters',
            (bool) preg_match('/^ITF J\d+\b/u', $name) => 'ITF Juniors',
            (bool) preg_match('/^ITF [MW]\d+\b/u', $name) => 'ITF World Tennis Tour',
            (bool) preg_match('/^ATP (250|500|1000)\b/u', $name) => 'ATP Tour',
            (bool) preg_match('/^WTA 250\b/u', $name) => 'WTA 250',
            default => null,
        };
    }

    // ------------------------------------------------------------------ pro circuits

    /**
     * Tennis Explorer's own name ("Heraklion 13 ITF", "Plovdiv challenger", "UTR Pro Tennis Series 3", "Angers")
     * with the prize money and draw from the tournament page.
     */
    public static function tennisExplorer(string $te, ?int $prizeUsd, string $gender, int $year): string
    {
        $te = trim(preg_replace('/\s+/u', ' ', $te));
        $women = $gender === 'women';

        if (preg_match('/^UTR Pro (Tennis |Match )?Series(?:\s+(\d+))?$/iu', $te, $m)) {
            $name = 'UTR Pro' . (stripos($m[1] ?? '', 'match') !== false ? ' Match' : '') . (isset($m[2]) ? ' ' . $m[2] : '');
        } elseif (preg_match('/^(.*?)(?:\s+\d+)?\s+ITF$/iu', $te, $m)) {
            $name = trim('ITF ' . self::itfLevel($prizeUsd, $women) . ' ' . self::city($m[1]));
        } elseif (preg_match('/^(.*?)(?:\s+\d+)?\s+challenger$/iu', $te, $m)) {
            $name = ($women ? 'WTA 125 ' : 'ATP Challenger ') . self::city($m[1]);
        } elseif (self::isSlam($te) || self::isKept($te)) {
            $name = $te;
        } else {
            $city = self::city(preg_replace('/(\s+\d+)?(\s+(ATP|WTA))?$/u', '', $te)); // "Hong Kong ATP" -> "Hong Kong"
            $level = $women ? self::wtaLevel($prizeUsd) : self::atpLevel($prizeUsd);
            $name = trim(($women ? 'WTA ' : 'ATP ') . $level . ' ' . $city);
        }
        return self::compose($name, $year);
    }

    /** WTA site entry: level ("ITF", "WTA 125", "WTA 250", "Grand Slam"), title ("WTT W35 - REIMS, FRANCE") and city. */
    public static function wta(string $level, string $title, string $city, string $groupName, int $year): string
    {
        if ($level === 'ITF' && preg_match('/\b(W\d+)\s*-\s*([^,]+)/u', $title, $m)) {
            $name = 'ITF ' . $m[1] . ' ' . self::city(preg_replace('/\s+\d+$/', '', trim($m[2])));
        } elseif (preg_match('/^WTA (\d+)$/', $level, $m)) {
            $place = $city !== '' ? $city : preg_replace('/\s+(125|\d+)$/', '', $groupName);
            $name = 'WTA ' . $m[1] . ' ' . self::city($place);
        } else {
            $name = trim(explode(' - ', $title)[0]) ?: Names::title($groupName); // Grand Slams, Finals
        }
        return self::compose($name, $year);
    }

    /** ITF level from the prize money: W15, W35, W50, W75, W100 for women, M15, M25 for men. */
    public static function itfLevel(?int $usd, bool $women): string
    {
        if (! $usd) {
            return '';
        }
        if (! $women) {
            return $usd <= 25000 ? 'M15' : 'M25';
        }
        return match (true) {
            $usd <= 25000 => 'W15',
            $usd <= 35000 => 'W35',
            $usd <= 50000 => 'W50',
            $usd <= 85000 => 'W75',
            default => 'W100',
        };
    }

    public static function wtaLevel(?int $usd): string
    {
        return match (true) {
            ! $usd => '',
            $usd < 250000 => '125',
            $usd < 700000 => '250',
            $usd < 2500000 => '500',
            default => '1000',
        };
    }

    public static function atpLevel(?int $usd): string
    {
        return match (true) {
            ! $usd => '',
            $usd < 1600000 => '250',
            $usd < 4500000 => '500',
            default => '1000',
        };
    }

    // ------------------------------------------------------------------ domestic

    /** "OP Beograda U12 M – Stari Košutnjak TK, Haron TK 5.12.2026." -> "OP Beograda U12 M" */
    private static function tenisBeograd(string $name): string
    {
        $name = preg_split('/\s+[–—-]\s+/u', $name)[0];
        return trim(preg_replace('/\s*\d{1,2}\.\d{1,2}\.(\d{4}\.?)?$/u', '', $name));
    }

    /** "Teniseri.com - C2 - Milina Liga" -> "Teniseri.com Milina Liga C2" */
    private static function teniseri(string $name): string
    {
        $parts = array_values(array_filter(array_map('trim', preg_split('/\s+-\s+/u', $name)), fn ($p) => $p !== ''));
        if (count($parts) === 3 && preg_match('/^C\d+$/i', $parts[1])) {
            return $parts[0] . ' ' . $parts[2] . ' ' . strtoupper($parts[1]);
        }
        return $name;
    }

    /**
     * Teniski veterani Srbije: "GM Open - Gornji Milanovac" -> "GM Open Gornji Milanovac",
     * "ITF MT200 Mi OPEN - Beograd" -> "ITF MT200 Beograd", "DAME Oktagon Open - Pančevo" -> "Oktagon Open Dame Pančevo".
     */
    private static function veterans(string $name, ?string $town): string
    {
        $parts = preg_split('/\s+-\s+/u', $name, 2);
        $title = trim($parts[0], " -");
        $place = isset($parts[1]) ? trim($parts[1]) : '';
        $town = self::serbianTown($place) ?? $town;
        $ladies = (bool) preg_match('/\bDAME\b/iu', $title);
        $title = trim(preg_replace('/\bDAME\b\s*-?\s*/iu', '', $title));
        if (preg_match('/\bITF\s*MT\s*(\d+)/iu', $title, $m)) {
            return trim('ITF MT' . $m[1] . ($ladies ? ' Dame' : '') . ' ' . self::townOrEmpty($town));
        }
        $title = self::tidy($title);
        if ($place !== '' && ! self::serbianTown($place)) {
            $town = $place; // "Zlatibor" is a place, not an opština
            $name = self::mentions($title, $place) ? $title : $title . ' ' . $place;
        } else {
            $name = self::withTown($title, $town);
        }
        if ($ladies) { // "Oktagon Open Dame Pančevo"
            $t = self::townOrEmpty($town) ?: (string) $town;
            $name = $t !== '' && str_ends_with($name, ' ' . $t) ? substr($name, 0, -strlen($t) - 1) . ' Dame ' . $t : $name . ' Dame';
        }
        return $name;
    }

    /** Tennis Europe junior event: "Djukic Open" in Beograd -> "Tennis Europe Djukic Open Beograd" */
    private static function tennisEurope(string $name, ?string $town): string
    {
        $name = self::tidy(preg_replace('/^Tennis Europe\s+/iu', '', $name));
        return self::withTown('Tennis Europe ' . $name, $town);
    }

    /** "ITF MT400 Pančevo" stays; a missing town is added. */
    private static function itfMasters(string $name, ?string $town): string
    {
        if (preg_match('/^ITF\s*(MT\s*\d+)/iu', $name, $m)) {
            $rest = trim(substr($name, strlen($m[0])));   // "Novi Beograd" stays, it is more exact than the opština
            return trim('ITF ' . str_replace(' ', '', strtoupper($m[1])) . ' ' . ($rest !== '' ? $rest : self::townOrEmpty($town)));
        }
        return self::withTown($name, $town);
    }

    // ------------------------------------------------------------------ helpers

    /** Shouting words to title case ("ZELENI" -> "Zeleni"), "Op"/"Memo" spelled out, hyphens between words to spaces. */
    public static function tidy(string $name): string
    {
        $name = preg_replace('/(?<=\p{L})\s*-\s*(?=\p{L})/u', ' ', $name);   // "Vršca-ZELENI" -> "Vršca ZELENI"
        $words = preg_split('/\s+/u', trim($name));
        foreach ($words as &$w) {
            $plain = trim($w, '()');
            if (in_array(mb_strtoupper($plain), self::ACRONYMS, true) && mb_strlen($plain) <= 4) {
                $w = str_replace($plain, mb_strtoupper($plain), $w);
            } elseif (preg_match('/\d/u', $w)) {
                continue;                                                    // "U12", "MT200", "TSS-10s", "C2"
            } elseif (mb_strlen($plain) > 2 && $plain === mb_strtoupper($plain)) {
                $w = Names::title($w);                                       // "SUPERSERIJA" -> "Superserija"
            } elseif ($plain === mb_strtolower($plain) && mb_strlen($plain) > 3) {
                $w = Names::title($w);                                       // "zeleni" -> "Zeleni"
            }
        }
        unset($w);
        $name = implode(' ', $words);
        $name = preg_replace('/^Memo\b\.?/u', 'Memorijal', $name);
        return trim(preg_replace('/\s+/u', ' ', $name));
    }

    /** Adds the Serbian town unless the name already mentions it (in any case form: "OP Šida", "Novog Sada"). */
    public static function withTown(string $name, ?string $town): string
    {
        $town = self::townOrEmpty($town);
        if ($town === '' || self::mentions($name, $town)) {
            return $name;
        }
        return $name . ' ' . $town;
    }

    /** Whether the name already names the place, in any case form ("OP Šida" names Šid, "Nis Open" names Niš). */
    private static function mentions(string $name, string $place): bool
    {
        if (SerbianTowns::find($name) === $place) {
            return true;
        }
        $k = ' ' . Names::key($name) . ' ';
        $p = Names::key($place);
        if ($p === '' || str_contains($k, ' ' . $p . ' ')) {
            return $p !== '';
        }
        if (! str_contains($p, ' ') && strlen($p) >= 3) {
            foreach (explode(' ', trim($k)) as $w) {
                if (str_starts_with($w, $p) && strlen($w) - strlen($p) <= 2) {
                    return true; // "sida" for "sid", "nisa" for "nis"
                }
            }
        }
        return false;
    }

    /** Year at the end, once, and nothing doubled. */
    public static function compose(string $name, ?int $year): string
    {
        [$name, $found] = self::takeYear($name);
        $year ??= $found;
        $name = trim(preg_replace('/\s+/u', ' ', $name), " -–—|·,");
        return $year ? "{$name} {$year}" : $name;
    }

    /** @return array{0: string, 1: ?int} name without its year(s), and the year */
    private static function takeYear(string $name): array
    {
        $year = null;
        if (preg_match_all('/(?<!\d)((?:19|20)\d\d)(?!\d)/u', $name, $m)) {
            $year = (int) end($m[1]);
            $name = preg_replace('/(?<!\d)(?:19|20)\d\d\.?(?!\d)/u', '', $name);
        }
        return [trim(preg_replace('/\s+/u', ' ', $name), " -–—|·,"), $year];
    }

    /** City in Serbian spelling when it is a Serbian town ("Belgrade" -> "Beograd"), otherwise as written. */
    private static function city(string $s): string
    {
        $s = trim($s);
        if ($s === mb_strtoupper($s)) {
            $s = preg_replace("/^'S-/u", "'s-", Names::title($s)); // 's-Hertogenbosch
        }
        return SerbianTowns::match($s) ?? $s;
    }

    private static function serbianTown(?string $s): ?string
    {
        return $s ? (SerbianTowns::match(trim($s)) ?? SerbianTowns::find($s)) : null;
    }

    private static function townOrEmpty(?string $town): string
    {
        return $town && $town !== '?' && SerbianTowns::match($town) ? SerbianTowns::match($town) : '';
    }

    private static function isSlam(string $name): bool
    {
        $k = str_replace('-', ' ', Names::key($name));
        foreach (self::SLAMS as $s) {
            if (str_starts_with($k, $s)) {
                return true;
            }
        }
        return false;
    }

    private static function isKept(string $name): bool
    {
        $k = Names::key($name);
        foreach (self::KEEP as $s) {
            if (str_contains($k, $s)) {
                return true;
            }
        }
        return false;
    }
}
