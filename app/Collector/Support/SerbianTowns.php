<?php

namespace App\Collector\Support;

/** Serbian municipalities, from the list the site already uses for the location picker. */
final class SerbianTowns
{
    private const ALIASES = ['belgrade' => 'Beograd', 'n sad' => 'Novi Sad', 'nis' => 'Niš', 'kg' => 'Kragujevac',
        'ns' => 'Novi Sad', 'new belgrade' => 'Beograd', 'novi beograd' => 'Beograd', 'bg' => 'Beograd', 'b palanka' => 'Bačka Palanka', 's mitrovica' => 'Sremska Mitrovica',
        'sapca' => 'Šabac', 'uzica' => 'Užice', 'novog sada' => 'Novi Sad', 'nisa' => 'Niš'];

    /** Short town names that are also ordinary words or club names; only accepted on their own, never inside a longer text. */
    private const AMBIGUOUS = ['ada', 'bor', 'bac', 'kula', 'mali idjos', 'opovo', 'crna trava', 'raca', 'ljig'];

    private static ?array $towns = null;

    /** Canonical town name, or null when $name is not a Serbian town. */
    public static function match(?string $name): ?string
    {
        if (! $name) {
            return null;
        }
        $key = Names::key($name);
        if (isset(self::ALIASES[$key])) {
            return self::ALIASES[$key];
        }
        if (self::$towns === null) {
            self::$towns = [];
            $json = json_decode((string) @file_get_contents(resource_path('js/assets/regions_serbia.json')), true);
            $countries = array_map(fn ($c) => Names::key($c), array_filter(array_values((array) (new \ReflectionClass(Countries::class))->getConstant('NAMES'))));
            foreach ($json['data'] ?? [] as $t) {
                $k = Names::key($t);
                if ($k !== '' && $k !== 'dropdown spacer' && ! in_array($k, $countries, true)) {
                    self::$towns[$k] = $t;
                }
            }
        }
        return self::$towns[$key] ?? null;
    }

    /**
     * Finds a Serbian town mentioned anywhere in the given texts (tournament name, address, club),
     * including Serbian case forms: "OP Inđije" -> Inđija, "OP Pančeva" -> Pančevo, "Novog Sada" -> Novi Sad,
     * "Čačka" -> Čačak, "Leskovca" -> Leskovac. Longer names win ("Bačka Palanka" before "Palanka").
     */
    public static function find(?string ...$texts): ?string
    {
        self::match('Beograd'); // loads the list
        foreach ($texts as $text) {
            if (! $text) {
                continue;
            }
            $words = array_values(array_filter(explode(' ', Names::key($text))));
            for ($n = 3; $n >= 1; $n--) {
                for ($i = 0; $i + $n <= count($words); $i++) {
                    foreach (self::variants(array_slice($words, $i, $n)) as $candidate) {
                        if ($n === 1 && strlen($candidate) < 4) {
                            continue;
                        }
                        if (isset(self::ALIASES[$candidate])) {
                            return self::ALIASES[$candidate];
                        }
                        if (isset(self::$towns[$candidate]) && ! in_array($candidate, self::AMBIGUOUS, true)) {
                            return self::$towns[$candidate];
                        }
                    }
                }
            }
        }
        return null;
    }

    /** Nominative candidates for a phrase in some case: every combination of per-word endings. */
    private static function variants(array $words): array
    {
        $per = array_map(function ($w) {
            $v = [$w];
            if (str_ends_with($w, 'e')) { $v[] = substr($w, 0, -1) . 'a'; }          // Inđije -> Inđija, Sente -> Senta
            if (str_ends_with($w, 'og') || str_ends_with($w, 'eg')) { $v[] = substr($w, 0, -2) . 'i'; } // Novog -> Novi
            if (str_ends_with($w, 'a')) {
                $base = substr($w, 0, -1);
                $v[] = $base . 'o';                                                  // Pančeva -> Pančevo
                $v[] = $base;                                                        // Beograda -> Beograd
                $v[] = $base . 'e';                                                  // Užica -> Užice
                if (preg_match('/^(.*)([bcdfghjklmnprstvz])([ckn])$/', $base, $m)) {  // Čačka -> Čačak, Leskovca -> Leskovac
                    $v[] = $m[1] . $m[2] . 'a' . $m[3];
                }
            }
            if (str_ends_with($w, 'u')) {                                            // u Beogradu, u Pančevu, u Vršcu
                $base = substr($w, 0, -1);
                $v[] = $base;
                $v[] = $base . 'o';
                if (preg_match('/^(.*)([bcdfghjklmnprstvz])([ckn])$/', $base, $m)) {
                    $v[] = $m[1] . $m[2] . 'a' . $m[3];
                }
            }
            return array_unique($v);
        }, $words);
        $out = [''];
        foreach ($per as $options) {
            $next = [];
            foreach ($out as $prefix) {
                foreach ($options as $o) {
                    $next[] = trim($prefix . ' ' . $o);
                }
            }
            $out = $next;
        }
        return $out;
    }
}
