<?php

namespace App\Collector\Sources;

use App\Collector\Contracts\Source;
use App\Collector\Data\CollectedEvent;
use App\Collector\Data\CollectedMatch;
use App\Collector\Data\CollectedPlayer;
use App\Collector\Data\SourceResult;
use App\Collector\Http\Fetcher;
use App\Collector\Support\Score;
use Carbon\CarbonImmutable;

/**
 * teniseri.com recreational leagues. Each season ("2026 - C1 - Milina Zimska") has a schedule
 * page (raspored.php) listing round date, both players and the games each won (pro set).
 */
final class TeniseriSource implements Source
{
    private const BASE = 'https://teniseri.com/';

    public function key(): string { return 'teniseri'; }
    public function label(): string { return 'teniseri.com lige'; }
    public function url(): string { return self::BASE . 'rliga.php'; }

    public function collect(Fetcher $http, CarbonImmutable $since): SourceResult
    {
        $result = new SourceResult();
        $html = $http->html(self::BASE . 'rliga.php');
        preg_match_all('/<option value="(\d+)"[^>]*>\s*([^<]*?)\s*(?=<)/u', $html, $opts, PREG_SET_ORDER);

        $checked = 0;
        foreach ($opts as [, $id, $label]) {
            $label = trim(html_entity_decode($label, ENT_QUOTES, 'UTF-8'));
            if ((int) $id === 0 || ! preg_match('/^(\d{4})\b/', $label, $y) || (int) $y[1] < $since->year) {
                continue;
            }
            // Daily runs read the newest three seasons; a backfill (--since in an earlier year) reads all of them.
            if (++$checked > 3 && $since->year >= (int) date('Y')) {
                break;
            }
            // The newest seasons often print a placeholder start date for every round, so their dates can't
            // be filtered; older seasons have real dates and only matches from $since on are taken.
            $this->season($http, $result, (int) $id, $label, $checked <= 3 ? null : $since);
        }

        if (! $result->matches && ! $result->skippedNotSerbian) {
            $result->status = SourceResult::EMPTY;
        }
        return $result;
    }

    private function season(Fetcher $http, SourceResult $result, int $id, string $label, ?CarbonImmutable $since): void
    {
        $url = self::BASE . 'raspored.php?sezona_id=' . $id;
        $html = $http->html($url);
        preg_match_all('/<tr>(.*?)<\/tr>/su', $html, $rows);

        $parsed = [];
        foreach ($rows[1] as $row) {
            if (! preg_match('/class="vreme"[^>]*>\s*(\d{2})\.(\d{2})\.(\d{4})/u', $row, $d)) {
                continue;
            }
            preg_match_all('/class="igrac"[^>]*>(.*?)<\/td>/su', $row, $names);
            preg_match_all('/class="gemovi"[^>]*>(.*?)<\/td>/su', $row, $games);
            if (count($names[1]) !== 2 || count($games[1]) !== 2) {
                continue;
            }
            $g = array_map(fn ($x) => trim(strip_tags($x)), $games[1]);
            if (! ctype_digit($g[0]) || ! ctype_digit($g[1]) || $g[0] === $g[1]) {
                continue; // not played yet
            }
            // The site often prints the season's start date for every round, so the date can't be
            // used to find new results: take every played match of the newest seasons and let the
            // stable match ID skip the ones already imported.
            $date = "{$d[3]}-{$d[2]}-{$d[1]}";
            // Some old seasons print "00.00.0000" for unscheduled rounds.
            if (! checkdate((int) $d[2], (int) $d[1], (int) $d[3]) || (int) $d[3] < 1990 || $date > now()->toDateString()
                || ($since && $date < $since->toDateString())) {
                continue;
            }
            $parsed[] = [$date, array_map(fn ($x) => trim(html_entity_decode(strip_tags($x), ENT_QUOTES, 'UTF-8')), $names[1]), (int) $g[0], (int) $g[1]];
        }
        if (! $parsed) {
            return;
        }

        $dates = array_column($parsed, 0);
        $county = null;
        foreach (config('collector.teniseri_locations', []) as $word => $place) {
            if ($place && stripos($label, $word) !== false) {
                $county = $place;
                break;
            }
        }
        $event = new CollectedEvent(
            name: 'Teniseri.com ' . $label,
            type: 'league',
            county: $county,
            dateBegin: min($dates),
            dateEnd: max($dates),
            link: self::BASE . 'rliga.php?sezona_id=' . $id,
            inSerbia: true,
        );

        foreach ($parsed as [$date, [$a, $b], $ga, $gb]) {
            $score = Score::fromSets([[$ga, $gb]]);
            $pa = CollectedPlayer::fromLastFirst($a, true);
            $pb = CollectedPlayer::fromLastFirst($b, true);
            $result->addMatch(new CollectedMatch(
                event: $event,
                date: $date,
                winners: [$score['winnerIsA'] ? $pa : $pb],
                losers: [$score['winnerIsA'] ? $pb : $pa],
                setScore: $score['set'],
                gameScore: $score['games'],
                sourceUrl: $url,
                externalId: 'teniseri:' . $id . ':' . implode('|', [mb_strtolower($a), mb_strtolower($b)]),
            ));
        }
    }
}
