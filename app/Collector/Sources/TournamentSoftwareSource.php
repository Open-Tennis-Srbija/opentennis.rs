<?php

namespace App\Collector\Sources;

use App\Collector\Contracts\Source;
use App\Collector\Data\CollectedEvent;
use App\Collector\Data\CollectedMatch;
use App\Collector\Data\CollectedPlayer;
use App\Collector\Data\SourceResult;
use App\Collector\Http\Fetcher;
use App\Collector\Support\Names;
use App\Collector\Support\Score;
use App\Collector\Support\SerbianTowns;
use Carbon\CarbonImmutable;

/**
 * Sites on the Tournament Software platform (itfmasters.tournamentsoftware.com, te.tournamentsoftware.com).
 * The site first shows a cookie banner; like any visitor, the collector accepts it. Then it searches the
 * tournaments held in Serbia, opens each tournament's results per day and keeps matches with a Serbian
 * player (every player carries a country code). Tournaments starting soon are added as upcoming events.
 */
final class TournamentSoftwareSource implements Source
{
    public function __construct(
        private readonly string $key,
        private readonly string $label,
        private readonly string $base,             // https://itfmasters.tournamentsoftware.com
        private readonly string $namePrefix = '',  // 'ITF ' for ITF Masters ("ITF MT400 Beograd 2025")
        private readonly ?string $seriesName = null,
        private readonly bool $secondFieldIsClub = false, // Tennis Europe lists the host club after the name
    ) {}

    public function key(): string { return $this->key; }
    public function label(): string { return $this->label; }
    public function url(): string { return $this->base . '/'; }

    public function collect(Fetcher $http, CarbonImmutable $since): SourceResult
    {
        $result = new SourceResult();
        $today = CarbonImmutable::today();
        $retired = 0;

        // Cookie banner: the same consent a visitor gives by clicking "accept".
        $http->get($this->base . '/');
        $http->post($this->base . '/cookiewall/Save', ['ReturnUrl' => '/', 'SettingsOpen' => 'false', 'CookiePurposes' => '1']);

        foreach ($this->tournaments($http, $since, $today->addDays(60)) as $t) {
            if ($t['begin']->gt($today)) {
                $result->events[] = $t['event']; // upcoming: add the tournament itself
                continue;
            }
            if ($t['end']->lt($since)) {
                continue;
            }
            $retired += $this->matches($http, $result, $t, $since, $today);
        }

        if ($retired) {
            $result->notes[] = "{$retired} mečeva nije dodato jer su predati ili nisu odigrani do kraja.";
        }
        if (! $result->matches && ! $result->events && ! $result->skippedNotSerbian) {
            $result->status = SourceResult::EMPTY;
        }
        return $result;
    }

    /** Tournaments held in Serbia between the two dates, from the site's search (paged). */
    private function tournaments(Fetcher $http, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $out = [];
        for ($page = 1; $page <= 20; $page++) {
            $html = $http->post($this->base . '/find/tournament/DoSearch', [
                'Page' => $page,
                'TournamentFilter.Q' => '',
                'TournamentFilter.DateFilterType' => 0,
                'TournamentFilter.StartDate' => $from->toDateString(),
                'TournamentFilter.EndDate' => $to->toDateString(),
                'TournamentExtendedFilter.CountryCode' => 'SRB',
                'TournamentExtendedFilter.SportID' => 0,
            ], ['X-Requested-With' => 'XMLHttpRequest'])->body();

            $new = 0;
            foreach (preg_split('#(?=<a[^>]+href="/sport/tournament\?id=)#', $html) as $chunk) {
                if (! preg_match('#href="/sport/tournament\?id=([0-9A-Fa-f-]{36})"#', $chunk, $id) || isset($out[strtolower($id[1])])) {
                    continue;
                }
                $fields = array_values(array_filter(array_map('trim', explode('|',
                    html_entity_decode(preg_replace('/<[^>]+>/', '|', $chunk), ENT_QUOTES | ENT_HTML5, 'UTF-8'))), fn ($x) => $x !== ''));
                $t = $this->tournament(strtolower($id[1]), $fields);
                if ($t) {
                    $out[$t['id']] = $t;
                    $new++;
                }
            }
            if ($new === 0) {
                break; // no more pages
            }
        }
        return array_values($out);
    }

    /** Search entry: name | organizer or club | city, Serbia | dd/mm/yyyy | to | dd/mm/yyyy | ... */
    private function tournament(string $id, array $f): ?array
    {
        $dates = [];
        $city = null;
        foreach ($f as $x) {
            if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $x, $d)) {
                $dates[] = CarbonImmutable::create((int) $d[3], (int) $d[2], (int) $d[1]);
            } elseif (! $city && preg_match('/^(.+),\s*Serbia$/i', $x, $c)) {
                $city = trim($c[1]);
            }
        }
        if (! $f || count($dates) < 1) {
            return null;
        }
        $begin = $dates[0];
        $end = $dates[1] ?? $begin;
        $town = SerbianTowns::find($city) ?? ($city ? Names::title($city) : null);

        // "MT400 Belgrade" -> "ITF MT400 Beograd 2025"; "POINT OPEN 2025" -> "Point Open 2025"
        $name = trim($f[0]);
        if ($name === mb_strtoupper($name)) {
            $name = Names::title($name); // "PROKUPLJE OPEN 2025" -> "Prokuplje Open 2025"
        }
        if ($city && $town) {
            // Serbian spelling in the name; New Belgrade keeps its own name there (opština is still Beograd)
            $name = str_ireplace($city, preg_match('/new belgrade/i', $city) ? 'Novi Beograd' : $town, $name);
        }
        $name = $this->namePrefix . $name;
        if (! preg_match('/\b20\d\d\b/', $name)) {
            $name .= ' ' . $begin->year;
        }
        $club = $this->secondFieldIsClub && isset($f[1]) && ! preg_match('#/|Serbia#i', $f[1]) ? Names::title($f[1]) : null;

        return [
            'id' => $id,
            'begin' => $begin,
            'end' => $end,
            'event' => new CollectedEvent(
                name: $name,
                type: 'tournament',
                dateBegin: $begin->toDateString(),
                dateEnd: $end->toDateString(),
                county: $town,
                courtName: $club,
                link: $this->base . '/tournament/' . $id,
                seriesName: $this->seriesName,
                inSerbia: true,
            ),
        ];
    }

    /** Reads every day of one tournament. Returns the number of matches skipped as retired/walkover. */
    private function matches(Fetcher $http, SourceResult $result, array $t, CarbonImmutable $since, CarbonImmutable $today): int
    {
        $page = $http->get($this->base . '/tournament/' . $t['id'] . '/Matches')->body();
        preg_match_all('#MatchesInDay\?date=(\d{8})#', $page, $m);
        $retired = 0;
        foreach (array_unique($m[1]) as $ymd) {
            $day = CarbonImmutable::createFromFormat('Ymd', $ymd)->startOfDay();
            if ($day->lt($since) || $day->gt($today)) {
                continue;
            }
            $html = $http->get($this->base . '/tournament/' . $t['id'] . '/Matches/MatchesInDay',
                ['date' => $ymd], ['X-Requested-With' => 'XMLHttpRequest'])->body();
            foreach (preg_split('#<div class="match match--list">#', $html) as $i => $block) {
                if ($i === 0) {
                    continue;
                }
                $retired += $this->match($result, $t, $day, $block);
            }
        }
        return $retired;
    }

    /** One match block. Returns 1 when skipped as retired/walkover, else 0. */
    private function match(SourceResult $result, array $t, CarbonImmutable $day, string $block): int
    {
        $draw = preg_match('#<span class="nav-link__value">([^<]+)</span>#', $block, $d) ? trim(html_entity_decode($d[1])) : '';
        preg_match_all('#<div class="match__row( has-won)?\s*">(.*?)(?=<div class="match__row[ "]|<div class="match__result|$)#s', $block, $rows, PREG_SET_ORDER);
        if (count($rows) !== 2) {
            return 0; // bye or not yet drawn
        }
        $sides = [];
        $winner = null;
        foreach ($rows as $i => [, $won, $row]) {
            preg_match_all('#data-nationality-id="([A-Z]*)"[^>]*>\s*<span class="nav-link__value">([^<]+)</span>#', $row, $p, PREG_SET_ORDER);
            $sides[$i] = array_map(function ($x) {
                $name = trim(preg_replace('/\[[^\]]*\]/', '', html_entity_decode($x[2], ENT_QUOTES, 'UTF-8')));
                return CollectedPlayer::fromFirstLast($name, $x[1] === 'SRB', 'ts:' . $name);
            }, $p);
            if ($won !== '') {
                $winner = $i;
            }
        }
        if ($winner === null || ! $sides[0] || count($sides[0]) !== count($sides[1])) {
            return 0; // not played yet
        }
        if (preg_match('/Walkover|Retired|w\.o\.|Ret\./i', strip_tags($block))) {
            return 1;
        }
        $sets = [];
        preg_match_all('#<ul class="points">(.*?)</ul>#s', $block, $uls);
        foreach ($uls[1] as $ul) {
            preg_match_all('#<li class="points__cell[^"]*">\s*(\d+)#', $ul, $c);
            if (count($c[1]) === 2) {
                $sets[] = [(int) $c[1][0], (int) $c[1][1]];
            }
        }
        if (! Score::isComplete($sets) || ! ($score = Score::fromSets($sets, $winner === 0))) {
            return 1;
        }
        $result->addMatch(new CollectedMatch(
            event: $t['event'],
            date: $day->toDateString(),
            winners: $sides[$winner],
            losers: $sides[1 - $winner],
            setScore: $score['set'],
            gameScore: $score['games'],
            sourceUrl: $this->base . '/tournament/' . $t['id'] . '/Matches',
            county: $t['event']->county,
            externalId: $this->key . ':' . $t['id'] . ':' . $day->format('Ymd') . ':' . $draw . ':'
                . implode('|', array_map(fn ($p) => mb_strtolower($p->fullName()), [...$sides[0], ...$sides[1]])),
        ));
        return 0;
    }
}
