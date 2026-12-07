<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/** Removes everything one collector run added. Shortcut for collector:cleanup --run={run}. */
class CollectorUndo extends Command
{
    protected $signature = 'collector:undo {run : Run number from the email} {--force : Do not ask for confirmation}';

    protected $description = 'Undo one collector run';

    public function handle(): int
    {
        return $this->call('collector:cleanup', [
            '--run' => [(int) $this->argument('run')],
            '--force' => $this->option('force'),
        ]);
    }
}
