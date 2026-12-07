<?php

namespace App\Collector\Support;

use Illuminate\Support\Str;

final class Names
{
    /** Removes emoji and pictographs ("🎾 OPEN" -> "OPEN"). */
    public static function stripEmoji(string $s): string
    {
        $s = preg_replace('/[\p{So}\p{Cs}\x{FE0F}\x{200D}\x{20E3}]/u', '', $s);
        return trim(preg_replace('/\s+/u', ' ', $s));
    }

    /**
     * Tournament/league name for the site: no emoji and no leading ordinal
     * ("16. Kikin Memorijal 2026" -> "Kikin Memorijal 2026"). The year and event numbers stay.
     */
    public static function eventName(string $s): string
    {
        $s = self::stripEmoji($s);
        $s = preg_replace('/^\s*\d{1,3}\s*\.\s*/u', '', $s);
        // Roman-numeral editions too ("XIII Memorijal ..." -> "Memorijal ..."); only before further words.
        $s = preg_replace('/^\s*(?=[IVXLC]+\.?\s+\S)(?:X{0,3})(?:IX|IV|V?I{0,3})\.?\s+/ui', '', $s);
        // A year that appears twice ("Wuhan Open 2025 2025", "2025 AUX · NINGBO OPEN 2025") is kept once, at the end.
        if (preg_match_all('/\b((?:19|20)\d\d)\b/u', $s, $years) && count($years[1]) > count(array_unique($years[1]))) {
            foreach (array_unique(array_diff_assoc($years[1], array_unique($years[1]))) as $y) {
                $s = trim(preg_replace('/\b' . $y . '\b/u', '', $s)) . ' ' . $y;
            }
        }
        $s = preg_replace('/\s+/u', ' ', $s);
        return trim($s, " \t-–—|·");
    }

    /** "milan STOJIĆ" -> "Milan Stojić" (keeps hyphenated parts capitalised). */
    public static function title(string $s): string
    {
        $s = self::stripEmoji($s);
        return mb_convert_case(mb_strtolower($s), MB_CASE_TITLE, 'UTF-8');
    }

    /** "Novak Djokovic" -> ["Novak", "Djokovic"]; "Ana Maria Lopez" -> ["Ana", "Maria Lopez"]. */
    public static function splitFirstLast(string $full): array
    {
        $parts = preg_split('/\s+/u', trim($full)) ?: [];
        if (count($parts) < 2) {
            return [self::title($full), ''];
        }
        $first = array_shift($parts);
        return [self::title($first), self::title(implode(' ', $parts))];
    }

    /**
     * Surname-first names.
     * "DJOKOVIC Novak"            -> ["Novak", "Djokovic"]   (upper-case words are the surname)
     * "IGNJATOVIC Vladimir Laki"  -> ["Vladimir", "Ignjatovic"] (trailing nickname dropped)
     * "Rajković Slobodan"         -> ["Slobodan", "Rajković"] (last word is the first name)
     */
    public static function splitLastFirst(string $full): array
    {
        $parts = preg_split('/\s+/u', trim($full)) ?: [];
        // Initials ("M.") tell apart people with the same name ("Jovanović Miloš M.", "Pavlović P. Zoran").
        // They are never the first name: keep them with the surname.
        $initials = array_values(array_filter($parts, fn ($p) => preg_match('/^\p{Lu}\.?$/u', $p)));
        if ($initials && count($parts) - count($initials) >= 2) {
            $rest = array_values(array_filter($parts, fn ($p) => ! preg_match('/^\p{Lu}\.?$/u', $p)));
            [$first, $last] = self::splitLastFirst(implode(' ', $rest));
            return [$first, trim($last . ' ' . implode(' ', $initials))];
        }
        if (count($parts) < 2) {
            return [self::title($full), ''];
        }
        $upper = [];
        foreach ($parts as $p) {
            if (mb_strlen($p) > 1 && $p === mb_strtoupper($p) && preg_match('/\p{L}/u', $p)) {
                $upper[] = $p;
            } else {
                break;
            }
        }
        if ($upper && count($upper) < count($parts)) {
            $rest = array_slice($parts, count($upper));
            return [self::title($rest[0]), self::title(implode(' ', $upper))];
        }
        $first = array_pop($parts);
        return [self::title($first), self::title(implode(' ', $parts))];
    }

    /** Accent-free lowercase key used to compare names ("Đoković" == "Djokovic"). */
    public static function key(string $s): string
    {
        $s = \Helper::formatName(trim($s));
        $s = Str::ascii($s);
        $s = strtolower(preg_replace('/[^a-zA-Z0-9]+/', ' ', $s));
        return trim(preg_replace('/\s+/', ' ', $s));
    }
}
