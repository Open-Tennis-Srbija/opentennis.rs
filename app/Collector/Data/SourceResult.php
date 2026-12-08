<?php

namespace App\Collector\Data;

/** What one source returned in one run. */
final class SourceResult
{
    public const OK = 'ok';
    public const EMPTY = 'empty';
    public const BLOCKED = 'blocked';
    public const NOT_CONFIGURED = 'not_configured';
    public const ERROR = 'error';

    /** @var CollectedMatch[] */
    public array $matches = [];

    /** @var CollectedEvent[] tournaments/leagues to add even without matches (events held in Serbia) */
    public array $events = [];

    /** Matches the source had where no player was Serbian and the match was played outside Serbia. */
    public int $skippedNotSerbian = 0;

    /** Lines worth showing in the email (e.g. "3 articles need a Claude key"). */
    public array $notes = [];

    public string $status = self::OK;
    public ?string $message = null;

    /** Keeps a match with at least one Serbian player, or any match played in Serbia. */
    public function addMatch(CollectedMatch $m): void
    {
        if (! $m->hasSerbianPlayer() && ! $m->event->inSerbia) {
            $this->skippedNotSerbian++;
            return;
        }
        $this->matches[] = $m;
    }

    public static function failed(string $status, string $message): self
    {
        $r = new self();
        $r->status = $status;
        $r->message = $message;
        return $r;
    }
}
