<?php

namespace App\Console\Commands;

use App\Collector\Cleanup;
use App\Models\Court;
use App\Models\League;
use App\Models\Player;
use App\Models\TennisMatch;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Removes rows the collector imported, found by their import_source / import_run_id marks.
 *
 *   php artisan collector:cleanup --all                 everything ever imported automatically
 *   php artisan collector:cleanup --source=teniseri     everything from one site
 *   php artisan collector:cleanup --run=12              everything from one run (same as collector:undo 12)
 *   php artisan collector:cleanup --since=2026-12-01    everything imported on or after a day
 *   php artisan collector:cleanup --played-before=2025-01-01   imported matches played before 2025
 *
 * Afterwards run `php artisan app:rebuild-charts` so the player charts match the data again.
 */
class CollectorCleanup extends Command
{
    protected $signature = 'collector:cleanup
        {--all : Remove everything the collector ever imported}
        {--source=* : Only rows from these sources (e.g. teniseri tvs)}
        {--run=* : Only rows from these runs}
        {--since= : Only rows imported on or after this date (Y-m-d)}
        {--played-before= : Only matches played before this date (Y-m-d); unused imported players, tournaments and courts go too}
        {--force : Do not ask for confirmation}';

    protected $description = 'Remove automatically imported matches, tournaments, courts and players';

    public function handle(Cleanup $cleanup): int
    {
        $sources = $this->option('source');
        $runs = array_map('intval', $this->option('run'));
        $since = $this->option('since');
        $playedBefore = $this->option('played-before');
        if (! $this->option('all') && ! $sources && ! $runs && ! $since && ! $playedBefore) {
            $this->error('Say what to remove: --all, --source=..., --run=..., --since=... or --played-before=...');
            return self::FAILURE;
        }

        $scope = function (Builder $q) use ($sources, $runs, $since, $playedBefore) {
            $q->whereNotNull($q->getModel()->getTable() . '.import_run_id');
            if ($playedBefore && $q->getModel() instanceof TennisMatch) {
                $q->where('date', '<', $playedBefore);
            }
            if ($sources) {
                $q->whereIn('import_source', $sources);
            }
            if ($runs) {
                $q->whereIn('import_run_id', $runs);
            }
            if ($since) {
                $q->where($q->getModel()->getTable() . '.created_at', '>=', $since);
            }
            return $q;
        };

        $this->table(['matches', 'tournaments/leagues', 'courts', 'players'], [[
            $scope(TennisMatch::query())->count(), $scope(League::query())->count(),
            $scope(Court::query())->count(), $scope(Player::query())->count(),
        ]]);
        if (! $this->option('force') && ! $this->confirm('Remove these rows?')) {
            return self::SUCCESS;
        }

        $this->line('Removing…');
        $counts = $cleanup->remove($scope);

        // Let the collector import these items again later.
        $items = DB::table('collector_items');
        if ($sources) {
            $items->whereIn('source', $sources);
        }
        if ($runs) {
            $items->whereIn('collector_run_id', $runs);
        }
        if ($since) {
            $items->where('created_at', '>=', $since);
        }
        if (! $playedBefore) {
            $items->delete();
        }
        // Forget source items whose rows no longer exist, so they can be collected again later.
        foreach (['match' => 'tennis_matches', 'league' => 'leagues', 'court' => 'courts', 'player' => 'players'] as $type => $table) {
            DB::table('collector_items')->where('record_type', $type)->whereNotNull('record_id')
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from($table)->whereColumn("{$table}.id", 'collector_items.record_id'))
                ->delete();
        }
        if ($runs) {
            DB::table('collector_runs')->whereIn('id', $runs)->update(['status' => 'undone', 'updated_at' => now()]);
        }

        $this->info(sprintf('Removed %d matches, %d tournaments/leagues, %d courts, %d players.',
            $counts['matches'], $counts['leagues'], $counts['courts'], $counts['players']));
        $this->line('Run `php artisan app:rebuild-charts` to refresh the player charts.');
        return self::SUCCESS;
    }
}
