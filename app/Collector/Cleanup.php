<?php

namespace App\Collector;

use App\Models\Court;
use App\Models\League;
use App\Models\Player;
use App\Models\TennisMatch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Removes imported rows: matches first (taking their points back exactly as the collector added them),
 * then imported players, tournaments/leagues and courts that nothing else uses any more.
 * Rows entered by people are never touched unless they were selected explicitly.
 */
final class Cleanup
{
    /**
     * @param callable(Builder): Builder $scope narrows each table's query (e.g. by import_source or import_run_id)
     * @return array{matches:int, players:int, leagues:int, courts:int}
     */
    public function remove(callable $scope): array
    {
        $counts = ['matches' => 0, 'players' => 0, 'leagues' => 0, 'courts' => 0];

        DB::transaction(function () use ($scope, &$counts) {
            foreach ($scope(TennisMatch::query())->orderByDesc('number')->get() as $match) {
                $winners = $match->winners()->get();
                $losers = $match->losers()->get();
                $share = $winners->count() === 2 ? 2 : 1;
                // Same rounding as the collector used when adding the points, so removal is exact.
                foreach ($winners as $p) {
                    $p->points -= (int) round($match->winner_point_gain / $share);
                    $p->save();
                }
                foreach ($losers as $p) {
                    $p->points -= (int) round($match->loser_point_gain / $share);
                    $p->save();
                }
                $match->players()->detach();
                $match->delete();
                $counts['matches']++;
            }

            // Close the gaps in the match numbers, keeping the existing order.
            $n = 0;
            foreach (TennisMatch::orderBy('number')->orderBy('id')->get(['id', 'number']) as $m) {
                if ((int) $m->number !== ++$n) {
                    TennisMatch::where('id', $m->id)->update(['number' => $n]);
                }
            }

            foreach ($scope(Player::query())->get() as $p) {
                if (! $p->matches()->exists()) {
                    Storage::disk('public')->delete('charts/' . $p->uri . '.php');
                    $p->delete();
                    $counts['players']++;
                }
            }
            foreach ($scope(League::query())->get() as $l) {
                if (! $l->matches()->exists()) {
                    $l->delete();
                    $counts['leagues']++;
                }
            }
            foreach ($scope(Court::query())->get() as $c) {
                if (! TennisMatch::where('court_id', $c->id)->exists() && ! League::where('court_id', $c->id)->exists()) {
                    $c->delete();
                    $counts['courts']++;
                }
            }
        });

        \Helpers::UpdateRanks();
        return $counts;
    }
}
