<?php

namespace App\Collector\Sources;

use App\Collector\Contracts\Source;
use App\Collector\Data\CollectedEvent;
use App\Collector\Data\CollectedMatch;
use App\Collector\Data\CollectedPlayer;
use App\Collector\Data\SourceResult;
use App\Collector\Http\Fetcher;
use App\Collector\Support\Countries;
use App\Collector\Support\Score;
use Carbon\CarbonImmutable;

/**
 * atptour.com results archive: tour events of the year, then each event's results page, which lists
 * matches by day with a country flag per player and the winner's score in the match notes.
 */
final class AtpSource implements Source
{
    private const BASE = 'https://www.atptour.com';

    public function key(): string { return 'atp'; }
    public function label(): string { return 'ATP Tour'; }
    public function url(): string { return self::BASE . '/en/tournaments'; }

    public function collect(Fetcher $http, CarbonImmutable $since): SourceResult
    {
        $result = new SourceResult();
        $today = CarbonImmutable::today();
        $skipped = 0;
        $done = 0;
        try {
            foreach (range($since->year, $today->year) as $year) {
                $archive = $http->html(self::BASE . '/en/scores/results-archive', ['year' => $year]);
                foreach ($this->events($archive, $year) as $e) {
                    if ($e['end']->lt($since) || $e['begin']->gt($today)) {
                        continue;
                    }
                    $skipped += $this->results($http, $result, $e, $since);
                    $done++;
                }
            }
        } catch (\App\Collector\Http\BlockedException $ex) {
            // Rate limit or challenge part way through: keep what was read; the next run continues,
            // since matches already imported are skipped.
            if (! $done) {
                throw $ex;
            }
            $result->notes[] = "ATP sajt je privremeno ograničio čitanje posle {$done} turnira. Ostatak stiže u sledećem pokretanju.";
        }
        if ($skipped) {
            $result->notes[] = "{$skipped} mečeva nije dodato jer su predati ili nisu odigrani do kraja.";
        }
        if (! $result->matches && ! $result->skippedNotSerbian) {
            $result->status = SourceResult::EMPTY;
        }
        return $result;
    }

    private function events(string $html, int $year): array
    {
        $out = [];
        preg_match_all('#<li>\s*<div class="tournament-info">(.*?)</li>#s', $html, $items);
        foreach ($items[1] as $it) {
            if (! preg_match('#href="(/en/scores/archive/[^"]+/results)"#', $it, $link)
                || ! preg_match('#<span class="name">([^<]+)</span>#', $it, $name)
                || ! preg_match('#<span class="Date">([^<]+)</span>#', $it, $date)) {
                continue;
            }
            $dates = $this->dates(trim($date[1]), $year);
            if (! $dates) {
                continue;
            }
            $flag = preg_match('#flags\.svg\#flag-([a-z]{3})#', $it, $f) ? $f[1] : null;
            $out[] = ['name' => html_entity_decode(trim($name[1]), ENT_QUOTES, 'UTF-8'), 'url' => self::BASE . $link[1],
                'begin' => $dates[0], 'end' => $dates[1], 'country' => $flag];
        }
        return $out;
    }

    /** "2 - 11 January, 2026" or "29 December, 2025 - 4 January, 2026". */
    private function dates(string $s, int $year): ?array
    {
        try {
            if (preg_match('/^(\d{1,2})\s*-\s*(\d{1,2}) (\w+), (\d{4})$/', $s, $m)) {
                $end = CarbonImmutable::parse("{$m[2]} {$m[3]} {$m[4]}");
                return [CarbonImmutable::parse("{$m[1]} {$m[3]} {$m[4]}"), $end];
            }
            if (preg_match('/^(.+?)\s+-\s+(.+)$/', $s, $m)) {
                $end = CarbonImmutable::parse(str_replace(',', '', $m[2]));
                $begin = CarbonImmutable::parse(str_replace(',', '', preg_match('/\d{4}/', $m[1]) ? $m[1] : $m[1] . ' ' . $end->year));
                return [$begin, $end];
            }
        } catch (\Throwable) {
        }
        return null;
    }

    private function results(Fetcher $http, SourceResult $result, array $e, CarbonImmutable $since): int
    {
        $html = $http->html($e['url']);
        $skipped = 0;
        $event = new CollectedEvent(
            name: $e['name'] . ' ' . $e['begin']->year,
            type: 'tournament',
            dateBegin: $e['begin']->toDateString(),
            dateEnd: $e['end']->toDateString(),
            county: Countries::name($e['country']),
            link: $e['url'],
            seriesName: 'ATP Tour',
            inSerbia: Countries::isSerbia($e['country']),
        );
        $days = preg_split('#<div class="tournament-day">\s*<h4>#', $html);
        array_shift($days);
        foreach ($days as $day) {
            if (! preg_match('/^\s*\w{3}, (\d{2} \w+, \d{4})/', $day, $d)) {
                continue;
            }
            $date = CarbonImmutable::parse(str_replace(',', '', $d[1]));
            if ($date->lt($since)) {
                continue;
            }
            preg_match_all('#<div class="match">(.*?)<div class="match-notes">([^<]*)</div>#s', $day, $matches, PREG_SET_ORDER);
            foreach ($matches as [, $body, $notes]) {
                if (! $event->inSerbia && ! str_contains($body, 'flag-srb')) {
                    $result->skippedNotSerbian++;
                    continue;
                }
                if (! preg_match('/wins the match ([\d\s\-()]+?)\s*\.?\s*$/', trim($notes), $sm) || preg_match('/ret|w\/o|walkover|default/i', $notes)) {
                    $skipped++;
                    continue;
                }
                $sets = Score::parseSets($sm[1]);
                if (! $sets || ! Score::isComplete($sets) || ! ($score = Score::fromSets($sets, true))) {
                    $skipped++;
                    continue;
                }
                $sides = preg_split('#<div class="stats-item">#', $body);
                array_shift($sides);
                if (count($sides) !== 2) {
                    continue;
                }
                $players = [];
                $winnerSide = null;
                foreach ($sides as $i => $side) {
                    $flag = preg_match('#flag-([a-z]{3})#', $side, $f) ? $f[1] : null;
                    // Only links inside the name block (the side also contains H2H/Stats links).
                    preg_match_all('#<div class="name">\s*<a href="/en/players/[^"]+">([^<]+)</a>#', $side, $names);
                    $players[$i] = array_map(fn ($n) => CollectedPlayer::fromFirstLast(html_entity_decode(trim($n), ENT_QUOTES, 'UTF-8'), Countries::isSerbia($flag)), $names[1]);
                    if (str_contains($side, 'class="winner"')) {
                        $winnerSide = $i;
                    }
                }
                if ($winnerSide === null || ! $players[0] || count($players[0]) !== count($players[1])) {
                    continue;
                }
                $result->addMatch(new CollectedMatch(
                    event: $event,
                    date: $date->toDateString(),
                    winners: $players[$winnerSide],
                    losers: $players[1 - $winnerSide],
                    setScore: $score['set'],
                    gameScore: $score['games'],
                    sourceUrl: $e['url'],
                    county: $event->county,
                    externalId: 'atp:' . $e['url'] . ':' . $date->toDateString() . ':' . implode('|', array_map(fn ($p) => mb_strtolower($p->fullName()), [...$players[0], ...$players[1]])),
                ));
            }
        }
        return $skipped;
    }
}
