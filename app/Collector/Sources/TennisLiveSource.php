<?php

namespace App\Collector\Sources;

use App\Collector\Contracts\Source;
use App\Collector\Data\CollectedEvent;
use App\Collector\Data\CollectedMatch;
use App\Collector\Data\CollectedPlayer;
use App\Collector\Data\SourceResult;
use App\Collector\Http\Fetcher;
use App\Collector\Support\Countries;
use App\Collector\Support\Names;
use App\Collector\Support\Score;
use Carbon\CarbonImmutable;

/**
 * tennislive.net daily pages (/2026-11-30/): every ATP, WTA, Challenger and ITF match of the day,
 * with a country flag per player. Only finished matches with a Serbian player are kept.
 */
final class TennisLiveSource implements Source
{
    private const BASE = 'https://www.tennislive.net';

    public function key(): string { return 'tennislive'; }
    public function label(): string { return 'TennisLive (ATP, WTA, Challenger, ITF)'; }
    public function url(): string { return self::BASE . '/'; }

    public function collect(Fetcher $http, CarbonImmutable $since): SourceResult
    {
        $result = new SourceResult();
        $retired = 0;
        // One page per day: going back years would mean thousands of requests. Older professional
        // results come from Tennis Explorer, ATP, WTA and the tennis APIs.
        $day = $since->max(CarbonImmutable::today()->subDays(60));
        $yesterday = CarbonImmutable::yesterday();
        while ($day->lte($yesterday)) {
            $retired += $this->day($http, $result, $day);
            $day = $day->addDay();
        }
        if ($retired) {
            $result->notes[] = "{$retired} mečeva nije dodato jer su predati ili nisu odigrani do kraja.";
        }
        if (! $result->matches && ! $result->skippedNotSerbian) {
            $result->status = SourceResult::EMPTY;
        }
        return $result;
    }

    private function day(Fetcher $http, SourceResult $result, CarbonImmutable $day): int
    {
        $url = self::BASE . '/' . $day->toDateString() . '/';
        $html = $http->html($url);
        $countries = $this->catalogCountries($html);
        $retired = 0;

        // Each tournament is a <table class="tl-lt">: a header tbody, then one tbody per match (two rows).
        preg_match_all('#<table class="tl-lt[^"]*"[^>]*>(.*?)</table>#s', $html, $tables);
        foreach ($tables[1] as $table) {
            if (! preg_match('#class="tl-lt-tour".*?<a href="([^"]+)"[^>]*>([^<]+)</a>#s', $table, $t)) {
                continue;
            }
            $tourUrl = $t[1];
            $tourName = trim(html_entity_decode($t[2], ENT_QUOTES, 'UTF-8'));
            $iso = $countries[$tourUrl] ?? null;
            $event = new CollectedEvent(
                name: $tourName . ' ' . $day->year,
                type: 'tournament',
                county: Countries::name($iso),
                link: self::BASE . $tourUrl,
                inSerbia: Countries::isSerbia($iso),
            );

            preg_match_all('#<tbody class="tl-lt-entry"[^>]*data-reconcile-key="([^"]+)"[^>]*>(.*?)</tbody>#s', $table, $entries, PREG_SET_ORDER);
            foreach ($entries as [, $key, $entry]) {
                // Only matches played in Serbia or with a Serbian flag are worth parsing.
                if (! $event->inSerbia && ! str_contains($entry, 'flags/circle/serbia.png')) {
                    if (str_contains($entry, '>Finished')) {
                        $result->skippedNotSerbian++;
                    }
                    continue;
                }
                if (! preg_match('#class="tl-lt-beg">\s*([A-Za-z.]+)#', $entry, $st) || $st[1] !== 'Finished') {
                    if (isset($st[1]) && preg_match('/Ret|W\.?O|Walk|Def/i', $st[1])) {
                        $retired++;
                    }
                    continue;
                }
                preg_match_all('#<tr>(.*?)</tr>#s', $entry, $rows);
                if (count($rows[1]) !== 2) {
                    continue;
                }
                [$sideA, $setsA] = $this->side($rows[1][0]);
                [$sideB, $setsB] = $this->side($rows[1][1]);
                if (! $sideA || count($sideA) !== count($sideB) || count($setsA) !== count($setsB)) {
                    continue;
                }
                $sets = array_map(null, $setsA, $setsB);
                if (! Score::isComplete($sets) || ! ($score = Score::fromSets($sets))) {
                    $retired++;
                    continue;
                }
                $result->addMatch(new CollectedMatch(
                    event: $event,
                    date: $day->toDateString(),
                    winners: $score['winnerIsA'] ? $sideA : $sideB,
                    losers: $score['winnerIsA'] ? $sideB : $sideA,
                    setScore: $score['set'],
                    gameScore: $score['games'],
                    sourceUrl: $url,
                    county: $event->county,
                    externalId: 'tennislive:' . $key,
                ));
            }
        }
        return $retired;
    }

    /** @return array{0: CollectedPlayer[], 1: int[]} players on one side and their games per set */
    private function side(string $row): array
    {
        $players = [];
        preg_match_all('#<img class="tl-lt-flag" src="[^"]*/flags/circle/([a-z-]+)\.png"[^>]*>\s*<a href="([^"]+)"[^>]*>\s*<span class="tl-lt-name-full">([^<]+)</span>#s', $row, $ps, PREG_SET_ORDER);
        foreach ($ps as [, $flag, $href, $name]) {
            $players[] = CollectedPlayer::fromFirstLast(html_entity_decode(trim($name), ENT_QUOTES, 'UTF-8'), $flag === 'serbia', 'tennislive:' . $href);
        }
        preg_match_all('#class="tl-lt-set tl-lt-set-\d+"[^>]*>(\d*)#', $row, $s);
        $games = array_map('intval', array_filter($s[1], fn ($x) => $x !== ''));
        return [$players, array_values($games)];
    }

    /** Tournament URL => ISO country code, from the page's embedded tournament catalogue. */
    private function catalogCountries(string $html): array
    {
        $out = [];
        if (preg_match_all('#"url":"(\\\\?/[^"]+)","tour":"[^"]*"(?:,"[a-zA-Z]+":(?:"[^"]*"|\d+))*?,"countryIso2":"([A-Z]{2})"#', $html, $m, PREG_SET_ORDER)) {
            foreach ($m as [, $url, $iso]) {
                $out[stripslashes($url)] = $iso;
            }
        }
        return $out;
    }
}
