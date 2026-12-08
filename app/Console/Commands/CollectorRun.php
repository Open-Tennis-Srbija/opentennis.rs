<?php

namespace App\Console\Commands;

use App\Collector\Collector;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class CollectorRun extends Command
{
    protected $signature = 'collector:run
        {sources?* : Source keys to run (default: all), e.g. tvs teniseri}
        {--dry-run : Show what would be added without writing anything}
        {--no-mail : Do not send the summary email}
        {--since= : Collect results from this date (Y-m-d); default is the configured lookback}';

    protected $description = 'Collect matches, tournaments, leagues and courts with Serbian players from external sites and email a summary';

    public function handle(Collector $collector): int
    {
        // History runs keep thousands of matches and large pages in memory.
        ini_set('memory_limit', '1024M');
        set_time_limit(0);

        if (! config('collector.enabled') && ! $this->argument('sources')) {
            $this->warn('Collector is disabled (COLLECTOR_ENABLED=false).');
            return self::SUCCESS;
        }

        $since = $this->option('since')
            ? CarbonImmutable::parse($this->option('since'))
            : CarbonImmutable::today()->subDays((int) config('collector.lookback_days', 14));

        $dry = (bool) $this->option('dry-run');
        $this->info(($dry ? '[dry run] ' : '') . 'Collecting since ' . $since->toDateString());

        $res = $collector->run($this->argument('sources'), $dry, ! $this->option('no-mail'), $since, fn ($l) => $this->line($l));

        $t = $res['report']->totals();
        $this->newLine();
        $this->info(sprintf('Run #%d: %d matches, %d tournaments/leagues, %d courts, %d players %s; %d duplicates; %d outside Serbia without a Serbian player.',
            $res['run'], $t['matches'], $t['events'], $t['courts'], $t['players'], $dry ? 'would be added' : 'added',
            $t['duplicates'], $t['not_serbian']));
        $this->line($res['notified'] ? 'Summary email sent.' : 'No email sent.');

        return self::SUCCESS;
    }
}
