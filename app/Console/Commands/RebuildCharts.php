<?php

namespace App\Console\Commands;

use App\Models\Player;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Rebuilds every chart cache file in one pass over all matches, in the same format the site writes
 * incrementally (Helpers::update_player_chart / UpdateStatsChart):
 *   charts/{player-uri}.php  points (running total) and rank on each date the player played
 *   charts/statistics.php    running totals of points, players and matches per date
 * Use after a bulk import or cleanup, or if the chart files are lost.
 */
class RebuildCharts extends Command
{
    protected $signature = 'app:rebuild-charts';

    protected $description = 'Rebuild all player and site statistics chart caches from the matches';

    public function handle(): int
    {
        $rows = DB::table('tennis_matches as m')
            ->join('match_players as mp', 'mp.tennis_match_id', '=', 'm.id')
            ->orderBy('m.date')->orderBy('m.number')
            ->get(['m.id', 'm.date', 'm.number', 'm.winner_point_gain', 'm.loser_point_gain', 'mp.player_id', 'mp.team']);

        // Group players per match to know singles/doubles.
        $matches = [];
        foreach ($rows as $r) {
            $matches[$r->id] ??= ['date' => substr((string) $r->date, 0, 10), 'w' => (int) $r->winner_point_gain, 'l' => (int) $r->loser_point_gain, 'players' => []];
            $matches[$r->id]['players'][] = [(int) $r->player_id, $r->team];
        }
        $byDate = [];
        foreach ($matches as $m) {
            $byDate[$m['date']][] = $m;
        }
        ksort($byDate);

        $uris = Player::pluck('uri', 'id')->all();
        $total = count($uris);
        $points = [];        // player id => running points
        $charts = [];        // player id => ['points' => [], 'rankings' => []]
        $stats = ['maxRank' => $total, 'points' => [], 'players' => [], 'matches' => []];
        $sumPoints = 0;
        $matchCount = 0;

        $this->output->progressStart(count($byDate));
        foreach ($byDate as $date => $list) {
            $played = [];
            foreach ($list as $m) {
                $share = count($m['players']) === 4 ? 2 : 1;
                foreach ($m['players'] as [$id, $team]) {
                    $gain = (int) round(($team === 'winner' ? $m['w'] : $m['l']) / $share);
                    $points[$id] = ($points[$id] ?? 0) + $gain;
                    $sumPoints += $gain;
                    $played[$id] = true;
                }
                $matchCount++;
            }
            // Rank of everyone who has played so far, by running points (ties by id, like a stable sort).
            $order = $points;
            uksort($order, fn ($a, $b) => [$order[$b], $a] <=> [$order[$a], $b]);
            $rank = array_flip(array_keys($order));
            foreach (array_keys($played) as $id) {
                $charts[$id]['points'][] = ['points' => $points[$id], 'date' => $date];
                $charts[$id]['rankings'][] = ['rank' => $rank[$id] + 1, 'date' => $date];
            }
            $stats['points'][] = ['date' => $date, 'points' => $sumPoints];
            $stats['players'][] = ['date' => $date, 'players' => count($points)];
            $stats['matches'][] = ['date' => $date, 'matches' => $matchCount];
            $this->output->progressAdvance();
        }
        $this->output->progressFinish();

        $disk = Storage::disk('public');
        $written = 0;
        foreach ($charts as $id => $c) {
            if (! isset($uris[$id])) {
                continue;
            }
            $c['maxRank'] = $total;
            $disk->put('charts/' . $uris[$id] . '.php', "<?php\n\nreturn " . var_export($c, true) . ";\n");
            $written++;
        }
        $disk->put('charts/statistics.php', "<?php\n\nreturn " . var_export($stats, true) . ";\n");

        $this->info("Wrote {$written} player charts and charts/statistics.php ({$matchCount} matches, " . count($byDate) . ' match days).');
        return self::SUCCESS;
    }
}
