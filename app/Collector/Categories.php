<?php

namespace App\Collector;

use App\Collector\Support\Names;
use Illuminate\Support\Facades\DB;

/**
 * Sets player categories 8–10 from the tournaments they played (rules page, "Kategorije tenisera"):
 *   10  on the ATP or WTA ranking list (and has played a pro tournament here, so a namesake is never promoted)
 *    9  played an ITF senior tournament (M15, M25, W15 … W100), or a bigger pro one (Challenger, ATP, WTA),
 *       and is not on the lists
 *    8  played an ITF junior tournament (J30 … J500)
 * Categories 1–7 are set by hand and are only ever raised here, never lowered.
 */
final class Categories
{
    /** Sources whose every tournament is a professional one. */
    private const PRO_SOURCES = ['tennisexplorer', 'wta', 'atp', 'tennislive', 'api_tennis', 'tennis_api'];

    /**
     * @param string[] $ranked names on the ATP/WTA ranking lists, in any word order
     * @return array<int, array{id: int, name: string, uri: string, old: string, new: string, reason: string}>
     */
    public static function update(array $ranked, bool $apply = true): array
    {
        // Every word of the name points to the ranked names that contain it, so "Nicolai Budkov" (stored
        // shorter) still finds "Budkov Kjaer Nicolai".
        $byWord = [];
        foreach (array_values($ranked) as $i => $n) {
            foreach (array_unique(explode(' ', Names::key($n))) as $w) {
                if ($w !== '') {
                    $byWord[$w][$i] = true;
                }
            }
        }
        $onList = function (string $first, string $last) use ($byWord): bool {
            $words = array_unique(array_filter(explode(' ', Names::key($first . ' ' . $last))));
            if (count($words) < 2 || min(array_map('strlen', $words)) < 2) {
                return false; // "N. Djokovic" or a single name is not enough
            }
            $hits = null;
            foreach ($words as $w) {
                $hits = $hits === null ? ($byWord[$w] ?? []) : array_intersect_key($hits, $byWord[$w] ?? []);
                if (! $hits) {
                    return false;
                }
            }
            return true;
        };

        [$junior, $senior, $pro] = self::tournamentClasses();
        $played = fn (array $leagueIds) => $leagueIds ? DB::table('match_players as mp')
            ->join('tennis_matches as m', 'm.id', '=', 'mp.tennis_match_id')
            ->whereIn('m.league_id', $leagueIds)->distinct()->pluck('mp.player_id')->flip()->all() : [];
        $playedJunior = $played($junior);
        $playedSenior = $played($senior);
        $playedPro = $played($pro);

        $changes = [];
        foreach (DB::table('players')->get(['id', 'first_name', 'last_name', 'category', 'uri']) as $p) {
            $isRanked = isset($playedPro[$p->id]) && $onList((string) $p->first_name, (string) $p->last_name);
            [$target, $reason] = match (true) {
                $isRanked => [10, 'na ATP ili WTA listi'],
                isset($playedSenior[$p->id]) => [9, 'igrao seniorski ITF ili profesionalni turnir'],
                isset($playedJunior[$p->id]) => [8, 'igrao juniorski ITF turnir'],
                default => [0, ''],
            };
            $current = ctype_digit((string) $p->category) ? (int) $p->category : 0;
            if ($target > $current) {
                $changes[] = ['id' => $p->id, 'name' => trim($p->first_name . ' ' . $p->last_name), 'uri' => $p->uri,
                    'old' => (string) $p->category, 'new' => (string) $target, 'reason' => $reason];
            }
        }

        if ($apply) {
            foreach (collect($changes)->groupBy('new') as $category => $rows) {
                foreach ($rows->pluck('id')->chunk(500) as $ids) {
                    DB::table('players')->whereIn('id', $ids->all())->update(['category' => (string) $category, 'updated_at' => now()]);
                }
            }
        }
        return $changes;
    }

    /** @return array{0: int[], 1: int[], 2: int[]} league ids: ITF junior, ITF senior or bigger pro, any pro */
    private static function tournamentClasses(): array
    {
        $series = DB::table('tournament_series')->pluck('name', 'id')->all();
        $junior = $senior = $pro = [];
        foreach (DB::table('leagues')->get(['id', 'name', 'tournament_series_id', 'import_source']) as $l) {
            $name = (string) $l->name;
            $s = $series[$l->tournament_series_id] ?? '';
            $masters = (bool) preg_match('/\bMT\s?\d+/i', $name);                // ITF Masters = veterans, not pros
            $isJunior = $s === 'ITF Juniors' || preg_match('/^(ITF )?J\d+\b/u', $name);
            $isItfSenior = ! $masters && ! $isJunior && ($s === 'ITF World Tennis Tour' || preg_match('/^(ITF )?[MW]\d+\b/u', $name));
            $isTour = in_array($s, ['ATP Tour', 'WTA 250'], true)
                || preg_match('/^(ATP|WTA)\b|challenger|\sCH$|\b125\b|Davis Cup|Billie Jean King|United Cup/iu', $name)
                || preg_match('/^(Australian Open|Roland[ -]Gar+os|Wimbledon|US Open)\b/iu', $name)
                || (preg_match('/\bMasters$/u', preg_replace('/\s+(19|20)\d\d$/', '', $name)) && ! $masters && ! preg_match('/^(Regionalni|TK|ITF)\b/u', $name));
            if ($isJunior) {
                $junior[] = $l->id;
            }
            if ($isItfSenior || ($isTour && ! $masters)) {
                $senior[] = $l->id;
            }
            if ($isJunior || $isItfSenior || $isTour || in_array($l->import_source, self::PRO_SOURCES, true)) {
                $pro[] = $l->id;
            }
        }
        return [$junior, $senior, $pro];
    }
}
