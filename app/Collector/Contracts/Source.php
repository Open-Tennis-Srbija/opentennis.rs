<?php

namespace App\Collector\Contracts;

use App\Collector\Data\SourceResult;
use App\Collector\Http\Fetcher;
use Carbon\CarbonImmutable;

interface Source
{
    /** Short machine key, e.g. "tvs". */
    public function key(): string;

    /** Name shown in the email, e.g. "Teniski veterani Srbije". */
    public function label(): string;

    /** Website shown in the email. */
    public function url(): string;

    /** Collect everything dated on or after $since. */
    public function collect(Fetcher $http, CarbonImmutable $since): SourceResult;
}
