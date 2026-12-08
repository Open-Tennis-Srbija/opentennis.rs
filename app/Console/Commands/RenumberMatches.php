<?php

namespace App\Console\Commands;

use App\Collector\Support\MatchNumbers;
use Illuminate\Console\Command;

/**
 * Puts the match numbers in date order: #1 is the oldest match, the newest has the highest number.
 * Matches on the same day keep their current order. Run with --check first to only see the count.
 */
class RenumberMatches extends Command
{
    protected $signature = 'app:renumber-matches {--check : Only report, change nothing}';

    protected $description = 'Number all matches by date (oldest = 1, newest = highest), without gaps';

    public function handle(): int
    {
        $check = (bool) $this->option('check');
        $r = MatchNumbers::renumber(! $check);

        $this->line("Matches: {$r['total']}");
        $this->line("Out of date order: {$r['out_of_order']}");
        if ($r['changed'] === 0) {
            $this->info('All match numbers are already in date order. Nothing to do.');
        } elseif ($check) {
            $this->warn("{$r['changed']} match numbers would change. Run without --check to fix them.");
        } else {
            $this->info("{$r['changed']} match numbers changed.");
        }
        return self::SUCCESS;
    }
}
