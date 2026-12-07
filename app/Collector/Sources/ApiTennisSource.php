<?php

namespace App\Collector\Sources;

use App\Collector\Contracts\Source;
use App\Collector\Data\CollectedEvent;
use App\Collector\Data\CollectedMatch;
use App\Collector\Data\CollectedPlayer;
use App\Collector\Data\SourceResult;
use App\Collector\Http\Fetcher;
use App\Collector\Support\Countries;
use Carbon\CarbonImmutable;

/**
 * api-tennis.com. Paid; needs API_TENNIS_KEY. get_fixtures returns finished matches with set scores;
 * players appear as "N. Djokovic", so each player's country comes from get_players, and the importer
 * matches the initial to an existing player (or skips the match when that is ambiguous).
 * Singles only (doubles show only abbreviated pairs).
 */
final class ApiTennisSource implements Source
{
    private const API = 'https://api.api-tennis.com/tennis/';

    /** @var array<string, array{name: string, serbian: bool}> */
    private array $players = [];

    public function key(): string { return 'api_tennis'; }
    public function label(): string { return 'api-tennis.com'; }
    public function url(): string { return 'https://api-tennis.com/documentation'; }

    public function collect(Fetcher $http, CarbonImmutable $since): SourceResult
    {
        $key = config('collector.keys.api_tennis');
        if (! $key) {
            return SourceResult::failed(SourceResult::NOT_CONFIGURED, 'Za ovaj izvor potreban je plaćeni pristup. Podešava ga administrator.');
        }
        $result = new SourceResult();
        $data = $http->json(self::API, ['method' => 'get_fixtures', 'APIkey' => $key,
            'date_start' => $since->toDateString(), 'date_stop' => CarbonImmutable::yesterday()->toDateString(), 'timezone' => 'Europe/Belgrade']);

        foreach ($data['result'] ?? [] as $m) {
            if (($m['event_status'] ?? '') !== 'Finished' || ! str_contains((string) ($m['event_type_type'] ?? ''), 'Singles')) {
                continue;
            }
            $a = $this->player($http, $key, (string) ($m['first_player_key'] ?? ''), (string) ($m['event_first_player'] ?? ''));
            $b = $this->player($http, $key, (string) ($m['second_player_key'] ?? ''), (string) ($m['event_second_player'] ?? ''));
            if (! $a['serbian'] && ! $b['serbian']) {
                $result->skippedNotSerbian++;
                continue;
            }
            $aWon = ($m['event_winner'] ?? '') === 'First Player';
            $sets = [];
            foreach ($m['scores'] ?? [] as $s) {
                $sets[] = [(int) $s['score_first'], (int) $s['score_second']];
            }
            $score = \App\Collector\Support\Score::isComplete($sets) ? \App\Collector\Support\Score::fromSets($sets, $aWon) : null;
            if (! $score) {
                continue;
            }
            $pa = CollectedPlayer::fromFirstLast($a['name'], $a['serbian'], 'apitennis:' . $m['first_player_key']);
            $pb = CollectedPlayer::fromFirstLast($b['name'], $b['serbian'], 'apitennis:' . $m['second_player_key']);
            $result->addMatch(new CollectedMatch(
                event: new CollectedEvent(
                    name: trim((string) $m['tournament_name'] . ' ' . ($m['tournament_season'] ?? '')),
                    type: 'tournament',
                ),
                date: (string) $m['event_date'],
                winners: [$aWon ? $pa : $pb],
                losers: [$aWon ? $pb : $pa],
                setScore: $score['set'],
                gameScore: $score['games'],
                sourceUrl: 'https://api-tennis.com/',
                externalId: 'apitennis:' . $m['event_key'],
            ));
        }
        if (! $result->matches && ! $result->skippedNotSerbian) {
            $result->status = SourceResult::EMPTY;
        }
        return $result;
    }

    private function player(Fetcher $http, string $key, string $playerKey, string $fallback): array
    {
        if (! isset($this->players[$playerKey])) {
            $p = $http->json(self::API, ['method' => 'get_players', 'APIkey' => $key, 'player_key' => $playerKey])['result'][0] ?? [];
            $this->players[$playerKey] = [
                'name' => (string) ($p['player_name'] ?? $fallback),
                'serbian' => Countries::isSerbia($p['player_country'] ?? null),
            ];
        }
        return $this->players[$playerKey];
    }
}
