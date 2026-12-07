<?php

namespace App\Collector\Sources;

use App\Collector\Contracts\Source;
use App\Collector\Data\CollectedEvent;
use App\Collector\Data\SourceResult;
use App\Collector\Http\Fetcher;
use App\Collector\Support\Names;
use App\Collector\Support\Pdf;
use Carbon\CarbonImmutable;

/**
 * teniskisavez.com (Teniski savez Srbije) competition calendar: the year's PDF lists every national
 * tournament (start date, name, age group, category, gender, organizer). Adds tournaments played
 * since the start date or starting within 60 days.
 */
final class TssCalendarSource implements Source
{
    private const BASE = 'https://teniskisavez.com';
    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'maj' => 5, 'jun' => 6,
        'jul' => 7, 'avg' => 8, 'sep' => 9, 'okt' => 10, 'nov' => 11, 'dec' => 12];

    public function key(): string { return 'tss'; }
    public function label(): string { return 'Teniski savez Srbije – kalendar takmičenja'; }
    public function url(): string { return self::BASE . '/kalendari-takmicenja/'; }

    public function collect(Fetcher $http, CarbonImmutable $since): SourceResult
    {
        $result = new SourceResult();
        if (! Pdf::available()) {
            return SourceResult::failed(SourceResult::NOT_CONFIGURED, 'Na serveru nedostaje program za čitanje PDF dokumenata. Javite administratoru.');
        }
        $until = CarbonImmutable::today()->addDays(60);
        $list = $http->html(self::BASE . '/kalendari-takmicenja/');
        foreach (range($since->year, $until->year) as $year) {
            if (! preg_match('#href="([^"]*kalendar-takmicenja-za-' . $year . '[^"]*)"#', $list, $a)) {
                continue;
            }
            $article = $http->html($a[1]);
            if (! preg_match('#href="([^"]+Kalendar-' . $year . '[^"]*\.pdf)"#i', $article, $p)) {
                continue;
            }
            foreach ($this->rows(Pdf::text($http, $p[1]), $year) as $row) {
                if ($row['date']->lt($since) || $row['date']->gt($until)) {
                    continue;
                }
                $result->events[] = $row['event'];
            }
        }
        if (! $result->events) {
            $result->status = SourceResult::EMPTY;
        }
        return $result;
    }

    private function rows(string $text, int $year): array
    {
        $rows = [];
        $date = null;
        foreach (explode("\n", $text) as $line) {
            if (preg_match('/^\s*(\d{1,2})\.\s*([a-zčćšđž]{3})\.?\s*(.*)$/u', mb_strtolower($line), $d) && isset(self::MONTHS[$d[2]])) {
                $date = CarbonImmutable::create($year, self::MONTHS[$d[2]], (int) $d[1]);
                $line = preg_replace('/^\s*\d{1,2}\.\s*\p{L}{3}\.?/u', '', $line);
            }
            $cols = preg_split('/\s{2,}/u', trim($line));
            // name | age group | [category] | gender | [organizer]
            if (! $date || count($cols) < 3 || ! preg_match('/^\d{2}$/', $cols[1] ?? '')) {
                continue;
            }
            $i = 2;
            $category = preg_match('/^\d$/', $cols[2]) ? $cols[$i++] : null;
            $gender = $cols[$i] ?? '';
            if (! preg_match('/^(M|Ž|M\+Ž)$/u', $gender)) {
                continue;
            }
            $organizer = isset($cols[$i + 1]) ? Names::title($cols[$i + 1]) : null;
            $name = trim($cols[0]);
            $isInternational = (bool) preg_match('/^(TE|J\d+|ITF)/u', $name);
            $city = \App\Collector\Support\SerbianTowns::match($isInternational ? $organizer : trim(preg_replace('/^(TSS\s+)?OP\s+/u', '', $name)));
            $label = $name . ' ' . $cols[1] . ' ' . $gender . ($category ? " (kat. {$category})" : '') . ($organizer && ! $isInternational ? " – {$organizer}" : '');

            $rows[] = ['date' => $date, 'event' => new CollectedEvent(
                name: Names::title($label) . ' ' . $year,
                type: 'tournament',
                dateBegin: $date->toDateString(),
                county: $city,
                courtName: $isInternational ? null : $organizer,
                link: self::BASE . '/kalendari-takmicenja/',
                inSerbia: true,
            )];
        }
        return $rows;
    }
}
