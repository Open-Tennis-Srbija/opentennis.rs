<?php

namespace App\Collector\Support;

/** Country codes to the Serbian names the site already uses in leagues.county ("Italija", "Francuska"...). */
final class Countries
{
    private const NAMES = [
        'rs' => 'Srbija', 'srb' => 'Srbija', 'it' => 'Italija', 'ita' => 'Italija', 'fr' => 'Francuska', 'fra' => 'Francuska',
        'es' => 'Španija', 'esp' => 'Španija', 'de' => 'Nemačka', 'ger' => 'Nemačka', 'deu' => 'Nemačka',
        'at' => 'Austrija', 'aut' => 'Austrija', 'ch' => 'Švajcarska', 'sui' => 'Švajcarska', 'che' => 'Švajcarska',
        'hr' => 'Hrvatska', 'cro' => 'Hrvatska', 'hrv' => 'Hrvatska', 'ba' => 'Bosna i Hercegovina', 'bih' => 'Bosna i Hercegovina',
        'me' => 'Crna Gora', 'mne' => 'Crna Gora', 'mk' => 'Severna Makedonija', 'mkd' => 'Severna Makedonija',
        'si' => 'Slovenija', 'slo' => 'Slovenija', 'svn' => 'Slovenija', 'hu' => 'Mađarska', 'hun' => 'Mađarska',
        'ro' => 'Rumunija', 'rou' => 'Rumunija', 'bg' => 'Bugarska', 'bul' => 'Bugarska', 'bgr' => 'Bugarska',
        'gr' => 'Grčka', 'gre' => 'Grčka', 'grc' => 'Grčka', 'tr' => 'Turska', 'tur' => 'Turska',
        'pt' => 'Portugal', 'por' => 'Portugal', 'prt' => 'Portugal', 'nl' => 'Nizuzemska', 'ned' => 'Nizuzemska', 'nld' => 'Nizuzemska',
        'be' => 'Belgija', 'bel' => 'Belgija', 'gb' => 'Velika Britanija', 'gbr' => 'Velika Britanija', 'uk' => 'Velika Britanija',
        'ie' => 'Irska', 'irl' => 'Irska', 'pl' => 'Poljska', 'pol' => 'Poljska', 'cz' => 'Češka', 'cze' => 'Češka',
        'sk' => 'Slovačka', 'svk' => 'Slovačka', 'se' => 'Švedska', 'swe' => 'Švedska', 'no' => 'Norveška', 'nor' => 'Norveška',
        'dk' => 'Danska', 'den' => 'Danska', 'dnk' => 'Danska', 'fi' => 'Finska', 'fin' => 'Finska', 'ee' => 'Estonija', 'est' => 'Estonija',
        'lt' => 'Litvanija', 'ltu' => 'Litvanija', 'lv' => 'Letonija', 'lat' => 'Letonija', 'lva' => 'Letonija',
        'lu' => 'Luksemburg', 'lux' => 'Luksemburg', 'cy' => 'Kipar', 'cyp' => 'Kipar', 'mt' => 'Malta', 'mlt' => 'Malta',
        'al' => 'Albanija', 'alb' => 'Albanija', 'ua' => 'Ukrajina', 'ukr' => 'Ukrajina', 'md' => 'Moldavija', 'mda' => 'Moldavija',
        'ge' => 'Gruzija', 'geo' => 'Gruzija', 'am' => 'Jermenija', 'arm' => 'Jermenija', 'az' => 'Azerbejdžan', 'aze' => 'Azerbejdžan',
        'kz' => 'Kazahstan', 'kaz' => 'Kazahstan', 'uz' => 'Uzbekistan', 'uzb' => 'Uzbekistan', 'ru' => 'Rusija', 'rus' => 'Rusija',
        'il' => 'Izrael', 'isr' => 'Izrael', 'eg' => 'Egipat', 'egy' => 'Egipat', 'tn' => 'Tunis', 'tun' => 'Tunis',
        'ma' => 'Maroko', 'mar' => 'Maroko', 'za' => 'Južna Afrika', 'rsa' => 'Južna Afrika', 'ae' => 'Ujedinjeni Arapski Emirati', 'uae' => 'Ujedinjeni Arapski Emirati', 'are' => 'Ujedinjeni Arapski Emirati',
        'qa' => 'Katar', 'qat' => 'Katar', 'in' => 'Indija', 'ind' => 'Indija', 'cn' => 'Kina', 'chn' => 'Kina',
        'jp' => 'Japan', 'jpn' => 'Japan', 'kr' => 'Južna Koreja', 'kor' => 'Južna Koreja', 'th' => 'Tajland', 'tha' => 'Tajland',
        'au' => 'Australija', 'aus' => 'Australija', 'nz' => 'Novi Zeland', 'nzl' => 'Novi Zeland',
        'us' => 'Sjedinjene Američke Države', 'usa' => 'Sjedinjene Američke Države', 'ca' => 'Kanada', 'can' => 'Kanada',
        'mx' => 'Meksiko', 'mex' => 'Meksiko', 'br' => 'Brazil', 'bra' => 'Brazil', 'ar' => 'Argentina', 'arg' => 'Argentina',
        'cl' => 'Čile', 'chi' => 'Čile', 'chl' => 'Čile', 'co' => 'Kolumbija', 'col' => 'Kolumbija', 'pe' => 'Peru', 'per' => 'Peru',
        'ec' => 'Ekvador', 'ecu' => 'Ekvador', 'bo' => 'Bolivija', 'bol' => 'Bolivija', 'uy' => 'Urugvaj', 'uru' => 'Urugvaj', 'ury' => 'Urugvaj',
        'py' => 'Paragvaj', 'par' => 'Paragvaj', 'pry' => 'Paragvaj', 've' => 'Venecuela', 'ven' => 'Venecuela',
        'do' => 'Dominikanska Republika', 'dom' => 'Dominikanska Republika', 'pr' => 'Portoriko', 'pur' => 'Portoriko', 'pri' => 'Portoriko',
        'sv' => 'El Salvador', 'esa' => 'El Salvador', 'slv' => 'El Salvador', 'gt' => 'Gvatemala', 'gua' => 'Gvatemala', 'gtm' => 'Gvatemala',
        'cr' => 'Kostarika', 'crc' => 'Kostarika', 'cri' => 'Kostarika', 'pa' => 'Panama', 'pan' => 'Panama',
        'sa' => 'Saudijska Arabija', 'ksa' => 'Saudijska Arabija', 'sau' => 'Saudijska Arabija', 'kw' => 'Kuvajt', 'kuw' => 'Kuvajt', 'kwt' => 'Kuvajt',
        'bh' => 'Bahrein', 'brn' => 'Bahrein', 'bhr' => 'Bahrein', 'om' => 'Oman', 'oma' => 'Oman', 'omn' => 'Oman', 'jo' => 'Jordan', 'jor' => 'Jordan',
        'lb' => 'Liban', 'lbn' => 'Liban', 'pk' => 'Pakistan', 'pak' => 'Pakistan', 'tw' => 'Tajvan', 'tpe' => 'Tajvan', 'twn' => 'Tajvan',
        'hk' => 'Hong Kong', 'hkg' => 'Hong Kong', 'sg' => 'Singapur', 'sgp' => 'Singapur', 'my' => 'Malezija', 'mas' => 'Malezija', 'mys' => 'Malezija',
        'id' => 'Indonezija', 'ina' => 'Indonezija', 'idn' => 'Indonezija', 'ph' => 'Filipini', 'phi' => 'Filipini', 'phl' => 'Filipini',
        'vn' => 'Vijetnam', 'vie' => 'Vijetnam', 'vnm' => 'Vijetnam', 'ng' => 'Nigerija', 'ngr' => 'Nigerija', 'nga' => 'Nigerija',
        'ke' => 'Kenija', 'ken' => 'Kenija', 'rw' => 'Ruanda', 'rwa' => 'Ruanda', 'dz' => 'Alžir', 'alg' => 'Alžir', 'dza' => 'Alžir',
        'is' => 'Island', 'isl' => 'Island', 'ice' => 'Island', 'ad' => 'Andora', 'and' => 'Andora', 'mc' => 'Monako', 'mon' => 'Monako', 'mco' => 'Monako',
        'li' => 'Lihtenštajn', 'lie' => 'Lihtenštajn', 'sm' => 'San Marino', 'smr' => 'San Marino', 'by' => 'Belorusija', 'blr' => 'Belorusija',
        'xk' => 'Kosovo', 'kos' => 'Kosovo',
    ];

    /** English country names (as some sites print them) to codes. */
    private const ENGLISH = ['united states' => 'us', 'usa' => 'us', 'great britain' => 'gb', 'united kingdom' => 'gb',
        'netherlands' => 'nl', 'czech republic' => 'cz', 'czechia' => 'cz', 'south korea' => 'kr', 'korea' => 'kr',
        'south africa' => 'za', 'new zealand' => 'nz', 'turkiye' => 'tr', 'bosnia and herzegovina' => 'ba',
        'north macedonia' => 'mk', 'united arab emirates' => 'ae', 'saudi arabia' => 'sa', 'dominican republic' => 'do',
        'puerto rico' => 'pr', 'hong kong' => 'hk', 'chinese taipei' => 'tw', 'el salvador' => 'sv', 'costa rica' => 'cr'];

    private const SERBIA_NAMES = ['serbia', 'srbija', 'srb', 'rs'];

    public static function name(?string $code): ?string
    {
        return $code ? (self::NAMES[strtolower($code)] ?? null) : null;
    }

    /** Serbian name for an English country name ("France", "Egypt"), or null. */
    public static function fromEnglish(?string $name): ?string
    {
        if (! $name) {
            return null;
        }
        $k = strtolower(trim($name));
        if (isset(self::ENGLISH[$k])) {
            return self::NAMES[self::ENGLISH[$k]] ?? null;
        }
        foreach (['fr' => 'france', 'it' => 'italy', 'es' => 'spain', 'de' => 'germany', 'at' => 'austria', 'ch' => 'switzerland',
            'hr' => 'croatia', 'si' => 'slovenia', 'hu' => 'hungary', 'ro' => 'romania', 'bg' => 'bulgaria', 'gr' => 'greece',
            'tr' => 'turkey', 'pt' => 'portugal', 'be' => 'belgium', 'pl' => 'poland', 'sk' => 'slovakia', 'se' => 'sweden',
            'no' => 'norway', 'dk' => 'denmark', 'fi' => 'finland', 'eg' => 'egypt', 'tn' => 'tunisia', 'ma' => 'morocco',
            'in' => 'india', 'cn' => 'china', 'jp' => 'japan', 'th' => 'thailand', 'au' => 'australia', 'ca' => 'canada',
            'mx' => 'mexico', 'br' => 'brazil', 'ar' => 'argentina', 'cl' => 'chile', 'co' => 'colombia', 'pe' => 'peru',
            'ec' => 'ecuador', 'il' => 'israel', 'ge' => 'georgia', 'kz' => 'kazakhstan', 'ua' => 'ukraine', 'me' => 'montenegro',
            'cy' => 'cyprus', 'lt' => 'lithuania', 'lv' => 'latvia', 'ee' => 'estonia', 'ie' => 'ireland', 'lu' => 'luxembourg',
            'qa' => 'qatar', 'ru' => 'russia', 'rs' => 'serbia', 'uz' => 'uzbekistan', 'am' => 'armenia', 'al' => 'albania'] as $code => $en) {
            if ($k === $en) {
                return self::NAMES[$code];
            }
        }
        return null;
    }

    /** Every Serbian country name this class can produce (for the location picker list). */
    public static function allNames(): array
    {
        return array_values(array_unique(self::NAMES));
    }

    public static function isSerbia(?string $codeOrName): bool
    {
        return $codeOrName !== null && in_array(strtolower(trim($codeOrName)), self::SERBIA_NAMES, true);
    }
}
