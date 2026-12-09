<?php

namespace App\Collector;

use App\Collector\Contracts\Source;
use App\Collector\Data\SourceResult;
use App\Collector\Http\BlockedException;
use App\Collector\Http\Fetcher;
use App\Collector\Support\Rankings;
use App\Mail\CollectorReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

final class Collector
{
    /** @param callable(string):void|null $out progress printer */
    public function run(array $onlySources, bool $dryRun, bool $mail, CarbonImmutable $since, ?callable $out = null): array
    {
        $out ??= fn () => null;
        $runId = DB::table('collector_runs')->insertGetId([
            'dry_run' => $dryRun,
            'status' => 'running',
            'started_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $report = new Report();
        $importer = new Importer($runId, $dryRun, $report);
        // Recalculating every player's rank after each match is fine for a daily run but far too slow
        // for a history backfill; then ranks are recalculated once at the end.
        $importer->deferRanks = $since->lt(CarbonImmutable::today()->subDays(60));
        $http = new Fetcher();

        foreach ($this->sources($onlySources) as $source) {
            $report->start($source);
            $out("→ {$source->label()} ({$source->url()})");
            $http->resetCookies();

            try {
                $result = $source->collect($http, $since);
            } catch (BlockedException $e) {
                // The email is read by volunteers: a plain sentence there, the technical detail in the log.
                Log::info("collector source {$source->key()} blocked", ['e' => $e->getMessage()]);
                $result = SourceResult::failed(SourceResult::BLOCKED, 'Sajt trenutno ne dozvoljava automatsko čitanje.');
            } catch (Throwable $e) {
                Log::warning("collector source {$source->key()} failed", ['e' => $e]);
                $result = SourceResult::failed(SourceResult::ERROR, 'Došlo je do greške pri čitanju sajta. Detalji su u logu servera.');
            }
            $report->result($source->key(), $result);

            // Oldest first, so points and match numbers build up in date order.
            $matches = $result->matches;
            usort($matches, fn ($a, $b) => strcmp($a->date, $b->date));

            foreach ($result->events as $event) {
                $this->safely($report, $source->key(), fn () => $importer->importEvent($source->key(), $event));
            }
            foreach ($matches as $m) {
                $this->safely($report, $source->key(), fn () => $importer->importMatch($source->key(), $m));
            }

            $s = $report->sources[$source->key()];
            $out(sprintf('   %s: %d found, %d added, %d duplicates, %d outside Serbia without a Serbian player%s',
                $s['status'], $s['found'], count($s['matches']), $s['duplicates'], $s['not_serbian'],
                $s['message'] ? ' – ' . $s['message'] : ''));
        }

        // Safety net: match numbers must follow the date (newest = highest), whatever happened meanwhile.
        if (! $dryRun && $report->totals()['matches'] > 0) {
            $fixed = \App\Collector\Support\MatchNumbers::renumber()['changed'];
            if ($fixed) {
                $out("Match numbers put back in date order: {$fixed} changed.");
            }
        }

        // Categories 8–10 (ranking lists, ITF tournaments) for everyone, new players included.
        if (! $dryRun) {
            try {
                $lists = Rankings::lists($http);
                $report->categories = Categories::update([...$lists['atp'], ...$lists['wta']]);
                if ($report->categories) {
                    $out('Player categories set: ' . count($report->categories) . '.');
                }
            } catch (Throwable $e) {
                Log::warning('collector categories failed', ['e' => $e]);
            }
        }

        if ($importer->deferRanks && ! $dryRun && $report->totals()['matches'] > 0) {
            $out('Recalculating player ranks…');
            \Helpers::UpdateRanks();
        }

        $notified = false;
        if ($mail && ! $dryRun && $report->anythingAdded()) {
            $notified = $this->notify($runId, $report);
        }

        DB::table('collector_runs')->where('id', $runId)->update([
            'status' => 'finished',
            'finished_at' => now(),
            'summary' => json_encode($report->sources, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            'notified_at' => $notified ? now() : null,
            'updated_at' => now(),
        ]);

        return ['run' => $runId, 'report' => $report, 'notified' => $notified];
    }

    /** @return Source[] */
    private function sources(array $only): array
    {
        $list = array_map(
            fn ($entry) => is_array($entry) ? new $entry[0](...$entry[1]) : app($entry),
            config('collector.sources', []),
        );
        if ($only) {
            $list = array_values(array_filter($list, fn (Source $s) => in_array($s->key(), $only, true)));
        }
        return $list;
    }

    private function safely(Report $report, string $key, callable $fn): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            Log::warning("collector import failed for {$key}", ['e' => $e]);
            $report->error($key, $e->getMessage());
        }
    }

    private function notify(int $runId, Report $report): bool
    {
        $to = app()->environment('production') ? config('collector.notify.to') : array_filter([config('collector.notify.dev_to')]);
        $mail = new CollectorReport($runId, $report);
        try {
            if ($to) {
                Mail::to($to)->send($mail);
            } else {
                Log::info('collector email (no recipient outside production)', ['html' => $mail->render()]);
            }
            return true;
        } catch (Throwable $e) {
            Log::error('collector email failed', ['e' => $e]);
            return false;
        }
    }
}
