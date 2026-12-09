<?php

namespace App\Console\Commands;

use App\Collector\Http\Fetcher;
use App\Collector\Sources\TennisExplorerSource;
use App\Collector\Sources\WtaSource;
use App\Collector\Support\TournamentNames;
use App\Models\League;
use App\Models\Player;
use App\Models\TournamentSeries;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Renames automatically collected tournaments and leagues to "Series, location, year"
 * ("ITF W50 Heraklion 2026", "OP Beograda U12 M 2026", "UTR Pro 3 2026"). Tournaments entered by hand
 * are never touched. Without --apply it only shows the new names and saves them to a CSV file.
 * Tennis Explorer and WTA tournaments need the internet: the level comes from their sites.
 */
class RenameTournaments extends Command
{
    protected $signature = 'app:rename-tournaments
        {--apply : Save the new names (otherwise only a preview)}
        {--source=* : Only these collector sources, e.g. --source=tenisbg}';

    protected $description = 'Rename automatically collected tournaments to "Series, location, year"';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $query = League::whereNotNull('import_source')->orderBy('import_source')->orderBy('date_begin');
        if ($sources = $this->option('source')) {
            $query->whereIn('import_source', $sources);
        }
        $leagues = $query->get();
        if ($leagues->isEmpty()) {
            $this->info('No automatically collected tournaments.');
            return self::SUCCESS;
        }

        $http = new Fetcher();
        $te = new TennisExplorerSource();
        $wta = $leagues->contains('import_source', 'wta') ? $this->wtaNames($http, $leagues->where('import_source', 'wta')) : [];

        $file = storage_path('app/tournament-renames-' . now()->format('Y-m-d-His') . '.csv');
        $csv = fopen($file, 'w');
        fputcsv($csv, ['id', 'source', 'old name', 'new name', 'series added', 'begins']);
        $seriesIds = TournamentSeries::pluck('id', 'name');
        $changed = 0;
        $bar = $this->output->createProgressBar($leagues->count());
        $rows = [];
        foreach ($leagues as $l) {
            $bar->advance();
            $new = $this->newName($l, $http, $te, $wta) ?? $l->name;
            // Series like the tournaments entered by hand (ITF MT400 Pančevo -> ITF Masters); one already set stays.
            $series = ! $l->tournament_series_id ? TournamentNames::series($new) : null;
            $seriesId = $series ? ($seriesIds[$series] ?? null) : null;
            if ($new === $l->name && ! $seriesId) {
                continue;
            }
            $changed++;
            $rows[] = [$l->import_source, $l->name, $new, $seriesId ? $series : ''];
            fputcsv($csv, [$l->id, $l->import_source, $l->name, $new, $seriesId ? $series : '', $l->date_begin?->toDateString()]);
            if ($apply) {
                if ($new !== $l->name) {
                    $l->name = $new;
                    $l->uri = $this->uniqueUri(Str::slug($new), $l->id);
                }
                if ($seriesId) {
                    $l->tournament_series_id = $seriesId;
                }
                $l->save();
            }
        }
        $bar->finish();
        fclose($csv);
        $this->newLine(2);

        if ($rows) {
            $this->table(['source', 'old name', 'new name', 'series added'], $rows);
        }
        $this->line("Tournaments checked: {$leagues->count()}, " . ($apply ? 'renamed' : 'would be renamed') . ": {$changed}");
        $this->line("List saved to {$file}");
        if (! $apply && $changed) {
            $this->warn('Nothing was changed. Run again with --apply to save the new names.');
        }
        return self::SUCCESS;
    }

    private function newName(League $l, Fetcher $http, TennisExplorerSource $te, array $wta): ?string
    {
        $year = $l->date_begin ? (int) $l->date_begin->format('Y') : null;
        switch ($l->import_source) {
            case 'tennisexplorer':
                $renamed = preg_match('/^(ITF|ATP|WTA) /', $l->name) || preg_match('/^UTR Pro (Match )?(\d+ )?(19|20)\d\d$/', $l->name);
                if (! $l->link || $renamed || preg_match('/^(Roland Garros|Wimbledon|US Open|Australian Open)\b/', $l->name)) {
                    return null; // no page to read, or already renamed
                }
                $raw = preg_replace('/\s+(19|20)\d\d$/', '', $l->name);
                $found = preg_match('/\b((?:19|20)\d\d)$/', $l->name, $m) ? (int) $m[1] : $year;
                return $te->eventName($http, $raw, $l->link, $found ?? (int) date('Y'));
            case 'wta':
                return $wta[$this->linkKey($l->link)] ?? $this->wtaFromName($l->name, $year);
            default:
                return TournamentNames::canonical($l->import_source, $l->name, $l->county, $year);
        }
    }

    /** New names of the WTA tournaments, read again from the WTA site. @return array<string, string> link => name */
    private function wtaNames(Fetcher $http, $leagues): array
    {
        $first = $leagues->min(fn ($l) => $l->date_begin?->toDateString()) ?? now()->toDateString();
        $out = [];
        try {
            $source = new WtaSource();
            foreach ($source->tournaments($http, CarbonImmutable::parse($first), CarbonImmutable::today()) as $t) {
                $e = $source->event($t);
                $out[$this->linkKey($e->link)] = $e->name;
            }
        } catch (\Throwable $e) {
            $this->warn('WTA site could not be read; WTA tournaments are renamed from their current names only.');
        }
        return $out;
    }

    /** Without the WTA site: "W35 Reims 2026" -> "ITF W35 Reims 2026", "Mumbai 125 2025" -> "WTA 125 Mumbai 2025". */
    private function wtaFromName(string $name, ?int $year): ?string
    {
        if (preg_match('/^(W\d+) (.+?)(?: ((?:19|20)\d\d))?$/u', $name, $m)) {
            return TournamentNames::compose("ITF {$m[1]} {$m[2]}", isset($m[3]) ? (int) $m[3] : $year);
        }
        if (preg_match('/^(.+?) 125(?: ((?:19|20)\d\d))?$/u', $name, $m)) {
            return TournamentNames::compose("WTA 125 {$m[1]}", isset($m[2]) ? (int) $m[2] : $year);
        }
        return null;
    }

    private function linkKey(?string $link): string
    {
        return rtrim(strtolower((string) $link), '/');
    }

    private function uniqueUri(string $base, int $selfId): string
    {
        $base = $base ?: 'turnir';
        $uri = $base;
        $i = 1;
        while (League::where('uri', $uri)->where('id', '!=', $selfId)->exists() || Player::where('uri', $uri)->exists()) {
            $uri = $base . '-' . $i++;
        }
        return $uri;
    }
}
