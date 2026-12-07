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
 * tennis-api.com (RapidAPI "tennis-api-atp-wta-itf"). Paid; needs TENNIS_API_KEY.
 * GET /tennis/v2/{atp|wta}/results/{start}/{end}?filter=PlayerCountry:SRB returns finished matches
 * with a Serbian player; player1 is the winner. Covers Grand Slams, tours, Challengers and ITF.
 */
final class TennisApiSource implements Source
{
    private const HOST = 'tennis-api-atp-wta-itf.p.rapidapi.com';

    public function key(): string { return 'tennis_api'; }
    public function label(): string { return 'tennis-api.com'; }
    public function url(): string { return 'https://docs.tennis-api.com/'; }

    public function collect(Fetcher $http, CarbonImmutable $since): SourceResult
    {
        $key = config('collector.keys.tennis_api');
        if (! $key) {
            return SourceResult::failed(SourceResult::NOT_CONFIGURED, 'Za ovaj izvor potreban je plaćeni pristup. Podešava ga administrator.');
        }
        $result = new SourceResult();
        $headers = ['X-RapidAPI-Key' => $key, 'X-RapidAPI-Host' => self::HOST];
        $end = CarbonImmutable::yesterday();
        $skipped = 0;

        foreach (['atp', 'wta'] as $tour) {
            for ($page = 1; $page <= 20; $page++) {
                try {
                    $data = $http->json('https://' . self::HOST . "/tennis/v2/{$tour}/results/{$since->toDateString()}/{$end->toDateString()}",
                        ['filter' => 'PlayerGroup:both;PlayerCountry:SRB', 'pageSize' => 500, 'pageNo' => $page], $headers);
                } catch (\App\Collector\Http\BlockedException $e) {
                    \Illuminate\Support\Facades\Log::warning('tennis-api refused the request', ['e' => $e->getMessage()]);
                    return SourceResult::failed(SourceResult::NOT_CONFIGURED, 'Pretplata za ovaj izvor još nije aktivna. Podešava je administrator.');
                }
                foreach ($data['data'] ?? [] as $m) {
                    if (($m['result_type'] ?? 'completed') !== 'completed') {
                        $skipped++;
                        continue;
                    }
                    $sets = Score::parseSets((string) ($m['result'] ?? ''));
                    if (! $sets || ! Score::isComplete($sets) || ! ($score = Score::fromSets($sets, true))) {
                        $skipped++;
                        continue;
                    }
                    $w = $this->side($m['player1'] ?? []);
                    $l = $this->side($m['player2'] ?? []);
                    if (! $w || count($w) !== count($l)) {
                        continue;
                    }
                    $t = $m['tournament'] ?? [];
                    $date = substr((string) ($m['date'] ?? ''), 0, 10);
                    $country = $t['countryAcr'] ?? null;
                    $result->addMatch(new CollectedMatch(
                        event: new CollectedEvent(
                            name: trim(($t['name'] ?? 'Turnir') . ' ' . substr($date, 0, 4)),
                            type: 'tournament',
                            dateBegin: isset($t['date']) ? substr($t['date'], 0, 10) : null,
                            county: Countries::name($country),
                            inSerbia: Countries::isSerbia($country),
                        ),
                        date: $date,
                        winners: $w,
                        losers: $l,
                        setScore: $score['set'],
                        gameScore: $score['games'],
                        sourceUrl: 'https://docs.tennis-api.com/',
                        county: Countries::name($country),
                        externalId: 'tennisapi:' . ($m['player1Id'] ?? '') . '-' . ($m['player2Id'] ?? '') . '-' . ($m['tournamentId'] ?? '') . '-' . ($m['roundId'] ?? ''),
                    ));
                }
                if (empty($data['hasNextPage'])) {
                    break;
                }
            }
        }
        if ($skipped) {
            $result->notes[] = "{$skipped} mečeva nije dodato jer su predati ili nisu odigrani do kraja.";
        }
        if (! $result->matches && ! $result->skippedNotSerbian) {
            $result->status = SourceResult::EMPTY;
        }
        return $result;
    }

    /** @return CollectedPlayer[] */
    private function side(array $p): array
    {
        $serbian = Countries::isSerbia($p['countryAcr'] ?? null);
        if (! empty($p['members'])) {
            return array_map(fn ($x) => CollectedPlayer::fromFirstLast((string) $x['name'], $serbian, 'tennisapi:' . ($x['id'] ?? '')), $p['members']);
        }
        return empty($p['name']) ? [] : [CollectedPlayer::fromFirstLast((string) $p['name'], $serbian, 'tennisapi:' . ($p['id'] ?? ''))];
    }
}
