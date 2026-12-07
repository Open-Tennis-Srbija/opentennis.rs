<?php

namespace App\Collector\Sources;

use App\Collector\Contracts\Source;
use App\Collector\Data\CollectedEvent;
use App\Collector\Data\SourceResult;
use App\Collector\Http\Fetcher;
use Carbon\CarbonImmutable;

/**
 * tenisbg.org.rs (Teniski savez Beograda). The calendar lists every tournament with dates, host clubs,
 * age category and format. Draws and results are published only as scanned PDFs (no text), so this
 * source adds the tournaments; their matches have to be entered by hand.
 */
final class TenisBeogradSource implements Source
{
    private const BASE = 'https://www.tenisbg.org.rs';
    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'maj' => 5, 'jun' => 6,
        'jul' => 7, 'avg' => 8, 'sep' => 9, 'okt' => 10, 'nov' => 11, 'dec' => 12];

    public function key(): string { return 'tenisbg'; }
    public function label(): string { return 'Teniski savez Beograda'; }
    public function url(): string { return self::BASE . '/turniri'; }

    public function collect(Fetcher $http, CarbonImmutable $since): SourceResult
    {
        $result = new SourceResult();
        $until = CarbonImmutable::today()->addDays(60);
        $seen = [];
        $withResults = 0;

        foreach (['/turniri', '/turniri?status=rezultati'] as $path) {
            $html = $http->html(self::BASE . $path);
            preg_match_all('/<a[^>]+href="\/turniri\/(\d+)"[^>]*>(.*?)<\/a>/s', $html, $cards, PREG_SET_ORDER);
            foreach ($cards as [, $id, $inner]) {
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $f = array_values(array_filter(array_map('trim', explode('|',
                    html_entity_decode(preg_replace('/<[^>]+>/', '|', $inner), ENT_QUOTES | ENT_HTML5, 'UTF-8'))), fn ($x) => $x !== ''));
                $dates = $this->dates($f[0] ?? '');
                if (! $dates || $dates[0]->gt($until) || $dates[1]->lt($since)) {
                    continue;
                }
                // Cards: dates | status | name | clubs | category | gender | formats... | surface | rank
                $i = 1;
                if (preg_match('/^(Rezultati|Prijave|Najavljen|Prijave zatvorene)/u', $f[$i] ?? '')) {
                    $withResults += str_starts_with($f[$i], 'Rezultati') ? 1 : 0;
                    $i++;
                }
                $name = $f[$i] ?? 'Turnir';
                $clubs = $f[$i + 1] ?? null;
                // Some cards have no host club: the next cell is already the age category.
                if ($clubs !== null && preg_match('/^(10s|U\d+|Seniori|Veterani|M|Ž|Meš)$/u', $clubs)) {
                    $clubs = null;
                    $i--;
                }
                $category = $f[$i + 2] ?? '';
                $gender = $f[$i + 3] ?? '';
                $label = trim("{$name} {$category} {$gender}") . ($clubs ? " – {$clubs}" : '');

                $result->events[] = new CollectedEvent(
                    name: $label . ' ' . $dates[0]->format('j.n.Y.'),
                    type: 'tournament',
                    dateBegin: $dates[0]->toDateString(),
                    dateEnd: $dates[1]->toDateString(),
                    county: 'Beograd',
                    courtName: $clubs ? trim(explode(',', $clubs)[0]) : null,
                    link: self::BASE . '/turniri/' . $id,
                    inSerbia: true,
                );
            }
        }

        if ($withResults) {
            $result->notes[] = "Rezultati {$withResults} turnira objavljeni su samo kao slika (skeniran dokument), pa ih ne možemo pročitati automatski. Te mečeve treba uneti ručno.";
        }
        if (! $result->events) {
            $result->status = SourceResult::EMPTY;
        }
        return $result;
    }

    /** "21 — 23. nov", "31. okt — 1. nov", "6 — 6. dec" -> [begin, end]; year chosen closest to today. */
    private function dates(string $s): ?array
    {
        if (! preg_match('/^(\d{1,2})\.?\s*(?:([a-zčćšđž]{3})\w*\.?)?\s*[—–-]\s*(\d{1,2})\.?\s*([a-zčćšđž]{3})/u', mb_strtolower($s), $m)) {
            return null;
        }
        $endMonth = self::MONTHS[$m[4]] ?? null;
        $beginMonth = $m[2] !== '' ? (self::MONTHS[$m[2]] ?? null) : $endMonth;
        if (! $endMonth || ! $beginMonth) {
            return null;
        }
        $today = CarbonImmutable::today();
        $best = null;
        foreach ([$today->year - 1, $today->year, $today->year + 1] as $y) {
            $end = CarbonImmutable::create($y, $endMonth, (int) $m[3]);
            if (! $best || abs($end->diffInDays($today)) < abs($best->diffInDays($today))) {
                $best = $end;
            }
        }
        $begin = CarbonImmutable::create($best->year - ($beginMonth > $endMonth ? 1 : 0), $beginMonth, (int) $m[1]);
        return [$begin, $best];
    }
}
