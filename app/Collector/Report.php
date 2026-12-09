<?php

namespace App\Collector;

use App\Collector\Contracts\Source;
use App\Collector\Data\CollectedEvent;
use App\Collector\Data\CollectedMatch;
use App\Collector\Data\SourceResult;

/** Everything a run did, per source. Feeds the console output, the email and collector_runs.summary. */
final class Report
{
    /** @var array<string, array> */
    public array $sources = [];

    /** @var array<array{name: string, uri: string, old: string, new: string, reason: string}> categories set automatically */
    public array $categories = [];

    public function start(Source $s): void
    {
        $this->sources[$s->key()] = [
            'label' => $s->label(),
            'url' => $s->url(),
            'status' => SourceResult::OK,
            'message' => null,
            'found' => 0,
            'not_serbian' => 0,
            'duplicates' => 0,
            'notes' => [],
            'matches' => [],
            'events' => [],
            'courts' => [],
            'players' => [],
            'errors' => [],
        ];
    }

    public function result(string $key, SourceResult $r): void
    {
        $s = &$this->sources[$key];
        $s['status'] = $r->status;
        $s['message'] = $r->message;
        $s['found'] = count($r->matches);
        $s['not_serbian'] = $r->skippedNotSerbian;
        $s['notes'] = array_merge($r->notes, $s['notes']);
    }

    public function match(string $key, CollectedMatch $m, string $eventName, ?string $url): void
    {
        $this->sources[$key]['matches'][] = [
            'event' => $eventName,
            'date' => $m->date,
            'text' => $m->describe(),
            'url' => $url,
            'source_url' => $m->sourceUrl,
        ];
    }

    public function event(string $key, CollectedEvent $e, ?string $url, string $begin): void
    {
        $this->sources[$key]['events'][] = [
            'name' => $e->name,
            'type' => $e->type,
            'date' => $begin,
            'county' => $e->county,
            'url' => $url,
            'source_url' => $e->link,
        ];
    }

    public function court(string $key, string $name, string $url): void
    {
        $this->sources[$key]['courts'][] = ['name' => $name, 'url' => $url];
    }

    public function player(string $key, string $name, string $url): void
    {
        $this->sources[$key]['players'][] = ['name' => $name, 'url' => $url];
    }

    public function note(string $key, string $message): void
    {
        if (count($this->sources[$key]['notes']) < 30) {
            $this->sources[$key]['notes'][] = $message;
        }
    }

    public function duplicate(string $key): void
    {
        $this->sources[$key]['duplicates']++;
    }

    public function error(string $key, string $message): void
    {
        $this->sources[$key]['errors'][] = $message;
    }

    public function addedCount(string $key): int
    {
        $s = $this->sources[$key];
        return count($s['matches']) + count($s['events']) + count($s['courts']) + count($s['players']);
    }

    public function totals(): array
    {
        $t = ['matches' => 0, 'events' => 0, 'courts' => 0, 'players' => 0, 'duplicates' => 0, 'not_serbian' => 0];
        foreach ($this->sources as $s) {
            foreach (['matches', 'events', 'courts', 'players'] as $k) {
                $t[$k] += count($s[$k]);
            }
            $t['duplicates'] += $s['duplicates'];
            $t['not_serbian'] += $s['not_serbian'];
        }
        return $t;
    }

    public function anythingAdded(): bool
    {
        $t = $this->totals();
        return ($t['matches'] + $t['events'] + $t['courts'] + $t['players']) > 0;
    }

    /** Sources that added something / added nothing / could not be read. */
    public function grouped(): array
    {
        $g = ['added' => [], 'nothing' => [], 'failed' => []];
        foreach ($this->sources as $key => $s) {
            if (in_array($s['status'], [SourceResult::BLOCKED, SourceResult::ERROR, SourceResult::NOT_CONFIGURED], true)) {
                $g['failed'][$key] = $s;
            } elseif ($this->addedCount($key) > 0) {
                $g['added'][$key] = $s;
            } else {
                $g['nothing'][$key] = $s;
            }
        }
        return $g;
    }
}
