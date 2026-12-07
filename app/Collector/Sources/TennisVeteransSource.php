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
 * teniskiveteranisrbije.com. The calendar page embeds every tournament as JSON (#jsonTurniri);
 * each tournament page embeds its matches (#jsonUtakmice). Only Serbian citizens may play.
 * Only /kalendar/ and /turnir/{id}/ are requested (the site has a scraper trap elsewhere).
 */
final class TennisVeteransSource implements Source
{
    private const BASE = 'https://www.teniskiveteranisrbije.com';

    public function key(): string { return 'tvs'; }
    public function label(): string { return 'Teniski veterani Srbije'; }
    public function url(): string { return self::BASE . '/kalendar/'; }

    public function collect(Fetcher $http, CarbonImmutable $since): SourceResult
    {
        $result = new SourceResult();
        $today = CarbonImmutable::today();
        $calendar = self::embeddedJson($http->html(self::BASE . '/kalendar/'), 'jsonTurniri') ?? [];

        foreach ($calendar as $t) {
            $begin = $this->date($t['pocetak_datum'] ?? null);
            if (! $begin) {
                continue;
            }
            $end = $this->date($t['kraj_datum'] ?? null);
            if (! $end || $end->lt($begin) || $end->diffInDays($begin, true) > 10) {
                $end = $begin;
            }
            $event = $this->event($t, $begin, $end);

            // Upcoming tournaments in the next 60 days: add the tournament itself.
            if ($begin->gt($today) && $begin->lte($today->addDays(60))) {
                $result->events[] = $event;
                continue;
            }
            // Played since $since: read its matches.
            if ($end->gte($since) && $begin->lte($today)) {
                $page = $http->html(self::BASE . '/turnir/' . (int) $t['turnir_id'] . '/');
                foreach (self::embeddedJson($page, 'jsonUtakmice') ?? [] as $u) {
                    $this->match($result, $event, $u, $begin, $end);
                }
                $result->events[] = $event; // so the tournament exists even if every match was a walkover
            }
        }

        if (! $result->matches && ! $result->events) {
            $result->status = SourceResult::EMPTY;
        }
        return $result;
    }

    private function event(array $t, CarbonImmutable $begin, CarbonImmutable $end): CollectedEvent
    {
        $name = (string) $t['naziv'];
        $name = preg_replace('/\b\d{1,2}\.\d{1,2}\.\d{4}\.?/u', '', $name);
        $name = preg_replace('/\s*-?\s*Serija\s*\d+\s*$/iu', '', $name);
        $name = trim(preg_replace('/\s+/u', ' ', $name), " -");

        $county = null;
        if (preg_match('/-\s*([^-]+?)\s*$/u', $name, $m) && mb_strlen($m[1]) <= 25) {
            $county = trim($m[1]);
        } elseif (! empty($t['lokacija']) && str_contains($t['lokacija'], ',')) {
            $county = trim(substr(strrchr($t['lokacija'], ','), 1));
        }
        if (! preg_match('/\b20\d\d\b/', $name)) {
            $name .= ' ' . $begin->year;
        }
        $club = trim(explode(',', (string) ($t['klub'] ?? ''))[0]);

        return new CollectedEvent(
            name: $name,
            type: 'tournament',
            dateBegin: $begin->toDateString(),
            dateEnd: $end->toDateString(),
            county: $county,
            courtName: $club ?: null,
            courtAddress: $t['lokacija'] ?? null,
            courtPhone: $t['kontakt'] ?? null,
            link: self::BASE . '/turnir/' . (int) $t['turnir_id'] . '/',
            seriesName: ! empty($t['itf']) ? 'ITF Masters' : 'Teniski Veterani Srbije',
            inSerbia: true,
        );
    }

    private function match(SourceResult $r, CollectedEvent $event, array $u, CarbonImmutable $begin, CarbonImmutable $end): void
    {
        $teams = [0 => [], 1 => []];
        $aWon = null;
        foreach ($u['clanovi'] ?? [] as $c) {
            $team = (int) ($c['tim'] ?? 0);
            $teams[$team][] = CollectedPlayer::fromLastFirst((string) $c['ime'], true, 'tvs:' . ($c['clan_id'] ?? ''));
            if ($team === 0) {
                $aWon = (bool) ($c['pobednik'] ?? false);
            }
        }
        $size = count($teams[0]);
        if ($size < 1 || $size > 2 || count($teams[1]) !== $size) {
            return; // bye or incomplete
        }
        $sets = Score::parseSets((string) ($u['rezultat'] ?? ''));
        $score = $sets ? Score::fromSets($sets, $aWon) : null;
        if (! $score) {
            return; // walkover, retirement or no score
        }
        $date = $begin->addDays(max(0, (int) ($u['kolo'] ?? 1) - 1));
        if ($date->gt($end)) {
            $date = $end;
        }
        $r->addMatch(new CollectedMatch(
            event: $event,
            date: $date->toDateString(),
            winners: $score['winnerIsA'] ? $teams[0] : $teams[1],
            losers: $score['winnerIsA'] ? $teams[1] : $teams[0],
            setScore: $score['set'],
            gameScore: $score['games'],
            sourceUrl: $event->link,
            county: $event->county,
        ));
    }

    private function date(?string $s): ?CarbonImmutable
    {
        return $s && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) ? CarbonImmutable::parse($s) : null;
    }

    /** Reads <div id="$id" data-json="..."> and decodes its HTML-escaped JSON. */
    public static function embeddedJson(string $html, string $id): ?array
    {
        if (! preg_match('/<[^>]*\bid="' . preg_quote($id, '/') . '"[^>]*>/', $html, $tag)) {
            return null;
        }
        if (! preg_match('/data-json="([^"]*)"/', $tag[0], $m)) {
            return null;
        }
        $data = json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
        return is_array($data) ? $data : null;
    }
}
