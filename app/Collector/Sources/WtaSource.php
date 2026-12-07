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
 * wtatennis.com via the public data service its pages use (api.wtatennis.com). Covers WTA tour and
 * WTA 125 events (ITF events are listed there but have no matches), with full names and country codes.
 * Singles and doubles.
 */
final class WtaSource implements Source
{
    private const API = 'https://api.wtatennis.com/tennis';

    public function key(): string { return 'wta'; }
    public function label(): string { return 'WTA (WTA i WTA 125 turniri)'; }
    public function url(): string { return 'https://www.wtatennis.com/tournaments'; }

    public function collect(Fetcher $http, CarbonImmutable $since): SourceResult
    {
        $result = new SourceResult();
        $today = CarbonImmutable::today();
        $retired = 0;

        foreach ($this->tournaments($http, $since, $today) as $t) {
            $group = $t['tournamentGroup'] ?? [];
            if (empty($group['id']) || ($group['level'] ?? '') === 'ITF') {
                continue; // the WTA service has no match data for ITF events; Tennis Explorer covers those
            }
            $data = $http->json(self::API . "/tournaments/{$group['id']}/{$t['year']}/matches");
            $event = $this->event($t);
            foreach ($data['matches'] ?? [] as $m) {
                if (($m['MatchState'] ?? '') !== 'F' || ! in_array($m['Winner'] ?? '', ['2', '3'], true)) {
                    continue;
                }
                $date = substr((string) ($m['MatchTimeStamp'] ?? ''), 0, 10);
                if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < $since->toDateString()) {
                    continue;
                }
                if (preg_match('/\b(ret|w\/o|wo|def)\b/i', (string) ($m['ResultString'] ?? ''))) {
                    $retired++;
                    continue;
                }
                $sets = [];
                for ($i = 1; $i <= 5; $i++) {
                    $a = $m["ScoreSet{$i}A"] ?? '';
                    $b = $m["ScoreSet{$i}B"] ?? '';
                    if ($a === '' || $b === '') {
                        break;
                    }
                    $sets[] = [(int) $a, (int) $b];
                }
                $aWon = $m['Winner'] === '2';
                if (! Score::isComplete($sets) || ! ($score = Score::fromSets($sets, $aWon))) {
                    $retired++;
                    continue;
                }
                $sideA = $this->side($m, 'A');
                $sideB = $this->side($m, 'B');
                if (! $sideA || ! $sideB || count($sideA) !== count($sideB)) {
                    continue;
                }
                $result->addMatch(new CollectedMatch(
                    event: $event,
                    date: $date,
                    winners: $aWon ? $sideA : $sideB,
                    losers: $aWon ? $sideB : $sideA,
                    setScore: $score['set'],
                    gameScore: $score['games'],
                    sourceUrl: 'https://www.wtatennis.com/tournaments/' . $group['id'] . '/' . strtolower(str_replace(' ', '-', $group['name'] ?? '')) . '/' . $t['year'],
                    county: $event->county,
                    externalId: 'wta:' . $group['id'] . ':' . $t['year'] . ':' . ($m['MatchID'] ?? ''),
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

    private function tournaments(Fetcher $http, CarbonImmutable $since, CarbonImmutable $today): array
    {
        $out = [];
        for ($page = 0; $page < 20; $page++) {
            $data = $http->json(self::API . '/tournaments/', [
                'page' => $page, 'pageSize' => 100,
                'from' => $since->subDays(7)->toDateString(), 'to' => $today->toDateString(),
            ]);
            foreach ($data['content'] ?? [] as $t) {
                if (($t['endDate'] ?? '') >= $since->toDateString() && ($t['startDate'] ?? '9999') <= $today->toDateString()) {
                    $out[] = $t;
                }
            }
            $total = (int) ($data['pageInfo']['numEntries'] ?? 0);
            if (($page + 1) * 100 >= $total) {
                break;
            }
        }
        return $out;
    }

    /** "WTT W35 - REIMS, FRANCE" -> "W35 Reims 2026"; WTA 125 "COURMAYEUR 125" -> "Courmayeur 125 2026". */
    private function event(array $t): CollectedEvent
    {
        $level = $t['tournamentGroup']['level'] ?? '';
        $title = (string) ($t['title'] ?? '');
        if ($level === 'ITF' && preg_match('/\b(W\d+)\s*-\s*([^,]+)/u', $title, $m)) {
            $name = $m[1] . ' ' . Names::title($m[2]);
        } elseif ($level === 'WTA 125') {
            $name = Names::title((string) $t['tournamentGroup']['name']);
            if (! str_contains($name, '125')) {
                $name .= ' 125';
            }
        } else {
            $name = trim(explode(' - ', $title)[0]) ?: Names::title((string) $t['tournamentGroup']['name']);
        }
        $country = $t['country'] ?? null;
        return new CollectedEvent(
            name: $name . ' ' . $t['year'],
            type: 'tournament',
            dateBegin: $t['startDate'] ?? null,
            dateEnd: $t['endDate'] ?? null,
            county: Countries::name($country) ?? Names::title((string) $country),
            link: 'https://www.wtatennis.com/tournaments/' . $t['tournamentGroup']['id'] . '/x/' . $t['year'],
            seriesName: $level === 'ITF' ? 'ITF World Tennis Tour' : null,
            inSerbia: Countries::isSerbia($country),
        );
    }

    /** @return CollectedPlayer[] */
    private function side(array $m, string $s): array
    {
        $players = [];
        foreach (['', '2'] as $n) {
            $first = trim((string) ($m["PlayerNameFirst{$s}{$n}"] ?? ''));
            $last = trim((string) ($m["PlayerNameLast{$s}{$n}"] ?? ''));
            if ($first === '' && $last === '') {
                continue;
            }
            $players[] = new CollectedPlayer(Names::title($first), Names::title($last),
                Countries::isSerbia($m["PlayerCountry{$s}{$n}"] ?? null), 'wta:' . ($m["PlayerID{$s}{$n}"] ?? ''));
        }
        return $players;
    }
}
