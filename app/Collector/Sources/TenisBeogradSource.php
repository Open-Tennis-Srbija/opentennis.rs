<?php

namespace App\Collector\Sources;

use App\Collector\Contracts\Source;
use App\Collector\Data\CollectedEvent;
use App\Collector\Data\CollectedMatch;
use App\Collector\Data\CollectedPlayer;
use App\Collector\Data\SourceResult;
use App\Collector\Http\Fetcher;
use App\Collector\Support\BracketOcr;
use App\Collector\Support\Ocr;
use App\Collector\Support\Pdf;
use App\Collector\Support\Score;
use Carbon\CarbonImmutable;

/**
 * tenisbg.org.rs (Teniski savez Beograda). The calendar lists every tournament with dates, host clubs,
 * age category and format. Results are published as draws saved as pictures: they are read with OCR
 * (see Ocr, BracketOcr) and every name is matched to the tournament's player list ("Status" PDF, real
 * text). Matches that can't be read with confidence are listed in the email for a volunteer.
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
        $ocrMissing = Ocr::missing();
        $unreadable = [];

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

                $event = new CollectedEvent(
                    name: $label . ' ' . $dates[0]->format('j.n.Y.'),
                    type: 'tournament',
                    dateBegin: $dates[0]->toDateString(),
                    dateEnd: $dates[1]->toDateString(),
                    county: 'Beograd',
                    courtName: $clubs ? trim(explode(',', $clubs)[0]) : null,
                    link: self::BASE . '/turniri/' . $id,
                    inSerbia: true,
                );
                $result->events[] = $event;

                // Finished tournament with results: read its draws.
                if (str_starts_with($f[1] ?? '', 'Rezultati') && ! $ocrMissing && ! $dates[1]->gt(CarbonImmutable::today())) {
                    array_push($unreadable, ...$this->results($http, $result, $event, $id, $dates[0]));
                }
            }
        }

        // History: the list shows only the current season. Older tournaments are still reachable by
        // number (/turniri/40), so walk back from the oldest listed one when $since asks for more.
        if ($seen && $since->lt(CarbonImmutable::today()->subDays(60))) {
            $oldestListed = min(array_map('intval', array_keys($seen)));
            $tooOld = 0;
            $gone = 0;
            for ($id = $oldestListed - 1; $id >= 1 && $tooOld < 5 && $gone < 10; $id--) {
                try {
                    $page = $http->html(self::BASE . '/turniri/' . $id);
                } catch (\App\Collector\Http\BlockedException $e) {
                    $gone++;
                    continue;
                }
                $gone = 0;
                [$event, $hasResults, $begin] = $this->detailEvent($http, $page, (string) $id);
                if (! $event) {
                    continue;
                }
                if ($begin->lt($since)) {
                    $tooOld++;
                    continue;
                }
                $tooOld = 0;
                $result->events[] = $event;
                $withResults += $hasResults ? 1 : 0;
                if ($hasResults && ! $ocrMissing) {
                    array_push($unreadable, ...$this->results($http, $result, $event, (string) $id, $begin, $page));
                }
            }
        }

        if ($withResults && $ocrMissing) {
            $result->notes[] = "Rezultati {$withResults} turnira objavljeni su kao slika, a na serveru nedostaje program za čitanje slika. Javite administratoru; do tada te mečeve treba uneti ručno.";
        }
        if ($unreadable) {
            $result->notes[] = 'Ove mečeve nismo mogli pouzdano da pročitamo sa slike žreba, pa ih treba uneti ručno: '
                . implode('; ', array_slice($unreadable, 0, 15)) . (count($unreadable) > 15 ? ' … i još ' . (count($unreadable) - 15) . '.' : '.');
        }
        if (! $result->events) {
            $result->status = SourceResult::EMPTY;
        }
        return $result;
    }

    /**
     * Reads one tournament's result draws. Adds the matches read with confidence and returns short
     * descriptions of those that could not be read.
     */
    private function results(Fetcher $http, SourceResult $result, CollectedEvent $event, string $id, CarbonImmutable $date, ?string $page = null): array
    {
        $page ??= $http->html(self::BASE . '/turniri/' . $id);
        preg_match_all('#<a href="(/media/[0-9a-f-]+)\?download=[^"]*"[^>]*class="document-card"[^>]*>(.*?)</a>#s', $page, $cards, PREG_SET_ORDER);
        $players = [];
        $draws = [];
        foreach ($cards as [, $media, $label]) {
            $label = trim(html_entity_decode(strip_tags($label), ENT_QUOTES, 'UTF-8'));
            if (str_starts_with($label, 'Status')) {
                array_push($players, ...$this->playerList(Pdf::text($http, self::BASE . $media . '?download=')));
            } elseif (str_starts_with($label, 'Rezultati')) {
                $draws[] = $media;
            }
        }
        if (! $players || ! $draws) {
            return [];
        }

        $unreadable = [];
        foreach ($draws as $media) {
            $res = $http->get(self::BASE . $media . '?download=');
            if (! $res->successful() || ! str_starts_with($res->body(), '%PDF')) {
                continue;
            }
            $tmp = tempnam(sys_get_temp_dir(), 'tsb');
            file_put_contents($tmp, $res->body());
            try {
                foreach (Ocr::pdfLines($tmp) as $lines) {
                    $read = BracketOcr::matches($lines, $players);
                    foreach ($read['matches'] as $m) {
                        $score = Score::fromSets($m['sets'], true);
                        if (! $score) {
                            continue;
                        }
                        $result->addMatch(new CollectedMatch(
                            event: $event,
                            date: $date->toDateString(),
                            winners: [CollectedPlayer::fromFirstLast($m['winner'], true)],
                            losers: [CollectedPlayer::fromFirstLast($m['loser'], true)],
                            setScore: $score['set'],
                            gameScore: $score['games'],
                            sourceUrl: self::BASE . '/turniri/' . $id,
                            county: 'Beograd',
                            externalId: 'tenisbg:' . $id . ':' . mb_strtolower($m['winner'] . '|' . $m['loser']),
                        ));
                    }
                    foreach ($read['problems'] as $p) {
                        $unreadable[] = $event->name . ': ' . $p;
                    }
                }
            } finally {
                @unlink($tmp);
            }
        }
        return $unreadable;
    }

    /**
     * Tournament from its own page (used for older tournaments that are no longer in the list).
     * The page has no year; it comes from the player list ("Početak: 06.06.2026.").
     *
     * @return array{0: ?CollectedEvent, 1: bool, 2: ?CarbonImmutable}
     */
    private function detailEvent(Fetcher $http, string $page, string $id): array
    {
        $f = array_values(array_filter(array_map('trim', explode('|',
            html_entity_decode(preg_replace('/<[^>]+>/', '|', preg_replace('#<(script|style)[^>]*>.*?</\1>#s', '', $page)), ENT_QUOTES | ENT_HTML5, 'UTF-8'))), fn ($x) => $x !== ''));
        $get = function (string $label) use ($f): ?string {
            $i = array_search($label, $f, true);
            return $i !== false ? ($f[$i + 1] ?? null) : null;
        };
        $name = preg_match('#<h1[^>]*>([^<]+)</h1>#', $page, $h) ? trim(html_entity_decode($h[1], ENT_QUOTES, 'UTF-8')) : null;
        $dates = $this->dates((string) $get('datum'));
        if (! $name || ! $dates) {
            return [null, false, null];
        }
        // Exact year from the player list, when there is one.
        if (preg_match('#<a href="(/media/[0-9a-f-]+)\?download=[^"]*"[^>]*class="document-card"[^>]*>\s*(?:<[^>]+>\s*)*Status#s', $page, $st)
            && preg_match('/Početak:\s*(\d{1,2})\.(\d{1,2})\.(\d{4})/u', Pdf::text($http, self::BASE . $st[1] . '?download='), $p)) {
            $begin = CarbonImmutable::create((int) $p[3], (int) $p[2], (int) $p[1]);
            $dates = [$begin, $begin->addDays(max(0, $dates[0]->diffInDays($dates[1])))];
        }
        $gender = ['Muško' => 'M', 'Žensko' => 'Ž', 'Mešovito' => 'Meš'][$get('pol') ?? ''] ?? ($get('pol') ?? '');
        $clubs = $get('Organizator:');
        $short = $name === 'Otvoreno prvenstvo Beograda' ? 'OP Beograda' : $name;
        $label = trim($short . ' ' . ($get('kategorija') ?? '') . ' ' . $gender) . ($clubs ? " – {$clubs}" : '');

        $event = new CollectedEvent(
            name: $label . ' ' . $dates[0]->format('j.n.Y.'),
            type: 'tournament',
            dateBegin: $dates[0]->toDateString(),
            dateEnd: $dates[1]->toDateString(),
            county: 'Beograd',
            courtName: $clubs ? trim(explode(',', $clubs)[0]) : null,
            link: self::BASE . '/turniri/' . $id,
            inSerbia: true,
        );
        return [$event, in_array('Rezultati', $f, true), $dates[0]];
    }

    /** Names from a "Status" document: "1   Strahinja Perić   Partizan   02.09.2013.   15   WC" */
    private function playerList(string $text): array
    {
        $names = [];
        foreach (explode("\n", $text) as $line) {
            $c = preg_split('/\s{2,}/u', trim($line));
            if (count($c) >= 3 && ctype_digit($c[0]) && preg_match('/\p{L}/u', $c[1])) {
                $names[] = trim($c[1]);
            }
        }
        return $names;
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
