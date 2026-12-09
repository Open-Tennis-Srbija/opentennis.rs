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
use App\Collector\Support\TournamentNames;
use Carbon\CarbonImmutable;

/**
 * tennisexplorer.com. Takes the ATP and WTA rankings filtered to Serbia, then each player's
 * "played matches" table for the year (ATP, WTA, Challenger, ITF). Singles only.
 * Opponents are shown as "Surname I.", so each opponent's page is read once for the full name and country.
 */
final class TennisExplorerSource implements Source
{
    private const BASE = 'https://www.tennisexplorer.com';

    /** @var array<string, array{name: string, serbian: bool}|null> player slug => full name, country */
    private array $people = [];

    /** @var array<string, array{prize: ?int, gender: string}> tournament page => prize money (USD) and draw */
    private array $tournaments = [];

    public function key(): string { return 'tennisexplorer'; }
    public function label(): string { return 'Tennis Explorer (ATP, WTA, Challenger, ITF)'; }
    public function url(): string { return self::BASE . '/ranking/atp-men/?country=serbia'; }

    public function collect(Fetcher $http, CarbonImmutable $since): SourceResult
    {
        $result = new SourceResult();
        $serbs = [];
        foreach (['atp-men', 'wta-women'] as $list) {
            $html = $http->html(self::BASE . "/ranking/{$list}/?country=serbia");
            preg_match_all('#href="/player/([^"/]+)/">([^<]+)</a>#', $html, $m, PREG_SET_ORDER);
            foreach ($m as [, $slug]) {
                $serbs[$slug] = true; // confirmed below from the player's own page
            }
        }

        $seen = [];
        $retired = 0;
        foreach (array_keys($serbs) as $slug) {
            // ?annual=all lists every season; only needed when looking back past this year.
            $html = $since->year < (int) date('Y')
                ? $http->html(self::BASE . "/player/{$slug}/", ['annual' => 'all'])
                : $http->html(self::BASE . "/player/{$slug}/");
            $me = $this->personFromPage($slug, $html);
            if (! $me || ! $me['serbian']) {
                continue; // the ranking page also lists a few players from other countries
            }
            foreach ($this->rows($html, $since) as $row) {
                if (isset($seen[$row['id']])) {
                    continue; // Serbian vs Serbian appears on both pages
                }
                $seen[$row['id']] = true;
                $sets = Score::parseSets($row['score']);
                if (! $sets || ! Score::isComplete($sets)) {
                    $retired++;
                    continue;
                }
                $score = Score::fromSets($sets, true); // winner is listed first
                if (! $score || ! $this->winnerWonMoreSets($score['set'])) {
                    continue;
                }
                $winner = $this->person($http, $row['winner']);
                $loser = $this->person($http, $row['loser']);
                if (! $winner || ! $loser) {
                    continue;
                }
                $country = Countries::name($row['flag']);
                $result->addMatch(new CollectedMatch(
                    event: new CollectedEvent(
                        name: $this->eventName($http, $row['tournament'], $row['tournamentUrl'], (int) substr($row['date'], 0, 4)),
                        type: 'tournament',
                        county: $country,
                        link: self::BASE . $row['tournamentUrl'],
                        inSerbia: Countries::isSerbia($row['flag']),
                    ),
                    date: $row['date'],
                    winners: [CollectedPlayer::fromLastFirst($winner['name'], $winner['serbian'], 'te:' . $row['winner'])],
                    losers: [CollectedPlayer::fromLastFirst($loser['name'], $loser['serbian'], 'te:' . $row['loser'])],
                    setScore: $score['set'],
                    gameScore: $score['games'],
                    sourceUrl: self::BASE . '/match-detail/?id=' . $row['id'],
                    county: $country,
                    externalId: 'te:' . $row['id'],
                ));
            }
        }

        if ($retired) {
            $result->notes[] = "{$retired} mečeva nije dodato jer su predati ili nisu odigrani do kraja.";
        }
        if (! $result->matches && ! $result->skippedNotSerbian) {
            $result->status = SourceResult::EMPTY;
        }
        return $result;
    }

    /** Singles rows of the current year's table dated on or after $since. */
    private function rows(string $html, CarbonImmutable $since): array
    {
        $rows = [];
        preg_match_all('#<div id="matches-(\d{4})-1-data"[^>]*>(.*?)</table>#s', $html, $blocks, PREG_SET_ORDER);
        foreach ($blocks as $block) {
            if ((int) $block[1] >= $since->year) {
                array_push($rows, ...$this->yearRows((int) $block[1], $block[2], $since));
            }
        }
        return $rows;
    }

    private function yearRows(int $year, string $table, CarbonImmutable $since): array
    {
        $rows = [];
        $tournament = null;
        $tournamentUrl = null;
        $flag = null;
        preg_match_all('#<tr class="([^"]*)">(.*?)</tr>#s', $table, $trs, PREG_SET_ORDER);
        foreach ($trs as [, $class, $tr]) {
            if (str_contains($class, 'head')) {
                if (preg_match('#<a href="([^"]+)">(?:<span class="fl fl-([a-z]+)">.*?</span>)?(?:<span[^>]*>.*?</span>)*([^<]+)</a>#s', $tr, $t)) {
                    $tournamentUrl = $t[1];
                    $flag = $t[2] ?: null;
                    $tournament = trim(html_entity_decode($t[3], ENT_QUOTES, 'UTF-8'));
                }
                continue;
            }
            if (! preg_match('#class="first time">(\d{2})\.(\d{2})\.#', $tr, $d)
                || ! preg_match('#class="t-name"><a href="/player/([^"/]+)/"[^>]*>.*?</a> - <a href="/player/([^"/]+)/"#s', $tr, $p)
                || ! preg_match('#match-detail/\?id=(\d+)"[^>]*>([^<]*)</a>#', $tr, $s)) {
                continue;
            }
            $date = CarbonImmutable::create($year, (int) $d[2], (int) $d[1]);
            if ($date->lt($since) || ! $tournament) {
                continue;
            }
            $rows[] = ['date' => $date->toDateString(), 'winner' => $p[1], 'loser' => $p[2], 'id' => $s[1],
                'score' => $s[2], 'tournament' => $tournament, 'tournamentUrl' => $tournamentUrl, 'flag' => $flag];
        }
        return $rows;
    }

    /** @return array{name: string, serbian: bool}|null */
    private function person(Fetcher $http, string $slug): ?array
    {
        if (! array_key_exists($slug, $this->people)) {
            $this->personFromPage($slug, $http->html(self::BASE . "/player/{$slug}/"));
        }
        return $this->people[$slug];
    }

    private function personFromPage(string $slug, string $html): ?array
    {
        if (! preg_match('#<h3>([^<]+)</h3>#', $html, $n)) {
            return $this->people[$slug] = null;
        }
        $country = preg_match('#Country: ([^<]+)#', $html, $c) ? trim($c[1]) : null;
        $name = trim(preg_replace('/\([^)]*\)/', '', html_entity_decode($n[1], ENT_QUOTES, 'UTF-8')));
        return $this->people[$slug] = ['name' => $name, 'serbian' => Countries::isSerbia($country)];
    }

    /** "Heraklion 13 ITF" -> "ITF W50 Heraklion 2026" (the level comes from the prize money on the tournament page). */
    public function eventName(Fetcher $http, string $teName, string $tournamentUrl, int $year): string
    {
        $info = $this->tournamentInfo($http, $tournamentUrl);
        return TournamentNames::tennisExplorer($teName, $info['prize'], $info['gender'], $year);
    }

    /**
     * Prize money in dollars and the draw from the tournament page header: "(40,000 $, clay, women)".
     *
     * @return array{prize: ?int, gender: string}
     */
    public function tournamentInfo(Fetcher $http, string $url): array
    {
        $path = preg_replace('#^https?://[^/]+#', '', $url);
        if (isset($this->tournaments[$path])) {
            return $this->tournaments[$path];
        }
        $gender = str_contains($path, 'women') ? 'women' : 'men';
        $prize = null;
        try {
            $html = $http->html(self::BASE . $path);
            if (preg_match('#<div class="box boxBasic lGray">\(([^)<]*)\)</div>#', $html, $m)) {
                $parts = array_map('trim', explode(',', preg_replace('/(?<=\d),(?=\d{3}(?!\d))/', '', $m[1])));
                foreach ($parts as $part) {
                    if (preg_match('/^([\d.]+)\s*([$€£])?|^([$€£])\s*([\d.]+)/u', $part, $p) && ($p[1] ?? '') . ($p[4] ?? '') !== '') {
                        $amount = (float) (($p[1] ?? '') !== '' ? $p[1] : $p[4]);
                        $currency = ($p[2] ?? '') ?: ($p[3] ?? '$');
                        $prize = (int) round($amount * ['$' => 1, '€' => 1.1, '£' => 1.3][$currency]);
                    } elseif (in_array(strtolower($part), ['women', 'men'], true)) {
                        $gender = strtolower($part);
                    }
                }
            }
        } catch (\Throwable) {
            // no page: name without the level
        }
        return $this->tournaments[$path] = ['prize' => $prize, 'gender' => $gender];
    }

    private function winnerWonMoreSets(string $set): bool
    {
        [$a, $b] = array_map('intval', explode(':', $set));
        return $a > $b;
    }
}
