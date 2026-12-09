<?php

namespace App\Console\Commands;

use App\Collector\Categories;
use App\Collector\Http\Fetcher;
use App\Collector\Support\Rankings;
use Illuminate\Console\Command;

/**
 * Sets player categories 8–10 automatically: 10 = on the ATP/WTA ranking list, 9 = played an ITF senior
 * (or bigger pro) tournament, 8 = played an ITF junior tournament. Categories are only raised, never lowered.
 * Run with --check first to see the changes without saving them.
 */
class UpdateCategories extends Command
{
    protected $signature = 'app:update-categories
        {--check : Only show the changes, save nothing}
        {--no-download : Use the saved ranking lists, do not download them again}';

    protected $description = 'Set player categories 8-10 from ranking lists and ITF tournaments';

    public function handle(): int
    {
        $lists = Rankings::lists(new Fetcher(), ! $this->option('no-download'));
        $this->line('Ranking lists: ATP ' . count($lists['atp']) . ' players, WTA ' . count($lists['wta']) . ' players.');
        foreach ($lists['notes'] as $note) {
            $this->warn($note);
        }

        $check = (bool) $this->option('check');
        $changes = Categories::update([...$lists['atp'], ...$lists['wta']], ! $check);
        if ($changes) {
            $this->table(['player', 'category', 'new', 'why'], array_map(fn ($c) => [$c['name'], $c['old'], $c['new'], $c['reason']], $changes));
        }
        $by = collect($changes)->countBy('new')->sortKeysDesc()->map(fn ($n, $k) => "{$k}: {$n}")->implode(', ');
        $this->info(($check ? 'Would change ' : 'Changed ') . count($changes) . ' players' . ($by ? " ({$by})" : '') . '.');
        if ($check && $changes) {
            $this->warn('Nothing was saved. Run without --check to save.');
        }
        return self::SUCCESS;
    }
}
