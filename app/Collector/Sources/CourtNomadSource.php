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
 * courtnomad.com public tournament pages. Each tournament page prints its bracket as
 * "Player A vs Player B 9:5 📅 27 Jun 2026, 11:00". CourtNomad shows no nationality, so only
 * tournaments in Serbian towns are read and their players are counted as Serbian.
 */
final class CourtNomadSource implements Source
{
    private const BASE = 'https://www.courtnomad.com';

    public function key(): string { return 'courtnomad'; }
    public function label(): string { return 'CourtNomad turniri'; }
    public function url(): string { return self::BASE . '/en/tournaments'; }

    public function collect(Fetcher $http, CarbonImmutable $since): SourceResult
    {
        $result = new SourceResult();
        $html = $http->html(self::BASE . '/en/tournaments');
        preg_match_all('#<a[^>]+href="/en/tournaments/([0-9a-f-]{36})"[^>]*>(.*?)</a>#s', $html, $cards, PREG_SET_ORDER);
        $abroad = 0;

        foreach ($cards as [, $id, $inner]) {
            $f = $this->cells($inner);
            $city = null;
            $date = null;
            foreach ($f as $c) {
                if (str_starts_with($c, '·') && ! $city && ! preg_match('/\d{4}/', $c)) {
                    $city = trim(ltrim($c, '· '));
                }
                if (preg_match('/(\d{1,2} [A-Z][a-z]{2} \d{4})/', $c, $m)) {
                    $date = CarbonImmutable::createFromFormat('j M Y', $m[1])->startOfDay();
                }
            }
            if (! $date || $date->lt($since->subDays(7))) {
                continue;
            }
            $county = $this->serbianTown($city);
            if (! $county) {
                $abroad++;
                continue;
            }
            $this->tournament($http, $result, $id, $county);
        }

        if ($abroad) {
            $result->notes[] = "{$abroad} turnira van Srbije nije dodato jer ovaj sajt ne navodi odakle su igrači.";
        }
        if (! $result->matches && ! $result->events) {
            $result->status = SourceResult::EMPTY;
        }
        return $result;
    }

    private function tournament(Fetcher $http, SourceResult $result, string $id, string $county): void
    {
        $url = self::BASE . '/en/tournaments/' . $id;
        $f = $this->cells(preg_replace('#<(script|style)[^>]*>.*?</\1>#s', '', $http->html($url)));

        $title = null;
        $club = null;
        $start = null;
        foreach ($f as $i => $c) {
            if ($c === '🔗 Share tournament' && $i > 0) {
                $title = $f[$i - 1];
                $club = $f[$i + 1] ?? null;
            }
            if ($c === 'Starts' && preg_match('/(\d{1,2} [A-Z][a-z]{2} \d{4})/', $f[$i + 1] ?? '', $m)) {
                $start = CarbonImmutable::createFromFormat('j M Y', $m[1])->startOfDay();
            }
        }
        if (! $title || ! $start) {
            return;
        }
        $event = new CollectedEvent(
            name: preg_match('/\b20\d\d\b/', $title) ? $title : $title . ' ' . $start->year,
            type: 'tournament',
            dateBegin: $start->toDateString(),
            county: $county,
            courtName: $club,
            link: $url,
            inSerbia: true,
        );
        $result->events[] = $event;

        // "A | vs | B | 9:5 | 📅 | 27 Jun 2026, 11:00"
        foreach ($f as $i => $c) {
            if ($c !== 'vs' || ! isset($f[$i - 1], $f[$i + 1], $f[$i + 2])) {
                continue;
            }
            $a = $f[$i - 1];
            $b = $f[$i + 1];
            if (in_array(strtolower($a), ['bye', 'tbd'], true) || in_array(strtolower($b), ['bye', 'tbd'], true)) {
                continue;
            }
            $sets = Score::parseSets($f[$i + 2]);
            $score = $sets ? Score::fromSets($sets) : null;
            if (! $score) {
                continue; // walkover or not played
            }
            $date = $start;
            if (($f[$i + 3] ?? '') === '📅' && preg_match('/(\d{1,2} [A-Z][a-z]{2} \d{4})/', $f[$i + 4] ?? '', $m)) {
                $date = CarbonImmutable::createFromFormat('j M Y', $m[1])->startOfDay();
            }
            $pa = CollectedPlayer::fromLastFirst($a, true);
            $pb = CollectedPlayer::fromLastFirst($b, true);
            $result->addMatch(new CollectedMatch(
                event: $event,
                date: $date->toDateString(),
                winners: [$score['winnerIsA'] ? $pa : $pb],
                losers: [$score['winnerIsA'] ? $pb : $pa],
                setScore: $score['set'],
                gameScore: $score['games'],
                sourceUrl: $url,
                county: $county,
                externalId: 'courtnomad:' . $id . ':' . mb_strtolower($a) . '|' . mb_strtolower($b),
            ));
        }
    }

    private function cells(string $html): array
    {
        $t = html_entity_decode(preg_replace('/<[^>]+>/', '|', $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return array_values(array_filter(array_map('trim', explode('|', $t)), fn ($x) => $x !== ''));
    }

    /** Serbian municipality name for a CourtNomad city, or null when the town is not in Serbia. */
    private function serbianTown(?string $city): ?string
    {
        return \App\Collector\Support\SerbianTowns::match($city);
    }
}
