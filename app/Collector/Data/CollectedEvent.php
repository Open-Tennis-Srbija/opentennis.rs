<?php

namespace App\Collector\Data;

/** A tournament or league as a source describes it. */
final class CollectedEvent
{
    public function __construct(
        public readonly string $name,
        public readonly string $type = 'tournament', // 'tournament' or 'league'
        public readonly ?string $dateBegin = null,   // Y-m-d
        public readonly ?string $dateEnd = null,     // Y-m-d
        public readonly ?string $county = null,      // city or country, as the site stores it
        public readonly ?string $courtName = null,
        public readonly ?string $courtAddress = null,
        public readonly ?string $courtPhone = null,
        public readonly ?string $link = null,
        public readonly ?string $seriesName = null,  // tournament_series.name to attach, if it exists
        public readonly bool $inSerbia = false,
    ) {}

    public function withName(string $name): self
    {
        return new self($name, $this->type, $this->dateBegin, $this->dateEnd, $this->county,
            $this->courtName, $this->courtAddress, $this->courtPhone, $this->link, $this->seriesName, $this->inSerbia);
    }

    public function withCounty(?string $county): self
    {
        return new self($this->name, $this->type, $this->dateBegin, $this->dateEnd, $county ?: $this->county,
            $this->courtName, $this->courtAddress, $this->courtPhone, $this->link, $this->seriesName, $this->inSerbia);
    }

    public function key(): string
    {
        // Weekly events can share a name; their own page tells them apart.
        return mb_strtolower($this->name) . '|' . $this->dateBegin . '|' . strtolower((string) $this->link);
    }
}
