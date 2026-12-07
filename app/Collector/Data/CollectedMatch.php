<?php

namespace App\Collector\Data;

final class CollectedMatch
{
    /**
     * @param CollectedPlayer[] $winners 1 for singles, 2 for doubles
     * @param CollectedPlayer[] $losers
     * @param string $gameScore games from the winner's side, e.g. "6:4,3:6,10:8"
     * @param string $setScore sets from the winner's side, e.g. "2:1"
     */
    public function __construct(
        public readonly CollectedEvent $event,
        public readonly string $date,
        public readonly array $winners,
        public readonly array $losers,
        public readonly string $setScore,
        public readonly string $gameScore,
        public readonly ?string $sourceUrl = null,
        public readonly ?string $county = null,
        public readonly ?string $externalId = null, // stable source ID; when set it replaces the computed key
    ) {}

    public function hasSerbianPlayer(): bool
    {
        foreach ([...$this->winners, ...$this->losers] as $p) {
            if ($p->serbian) {
                return true;
            }
        }
        return false;
    }

    public function isDoubles(): bool
    {
        return count($this->winners) === 2 && count($this->losers) === 2;
    }

    public function describe(): string
    {
        $w = implode(' / ', array_map(fn ($p) => $p->fullName(), $this->winners));
        $l = implode(' / ', array_map(fn ($p) => $p->fullName(), $this->losers));
        return "{$w} – {$l} {$this->gameScore}";
    }

    /** Stable key for "this exact item from this source". */
    public function externalKey(): string
    {
        if ($this->externalId) {
            return sha1($this->externalId);
        }
        $names = array_map(fn ($p) => mb_strtolower($p->fullName()), [...$this->winners, ...$this->losers]);
        sort($names);
        return sha1(implode('|', [$this->event->key(), $this->date, implode(',', $names), $this->gameScore]));
    }
}
