<?php

namespace App\Collector\Sources;

use App\Collector\Contracts\Source;
use App\Collector\Data\SourceResult;
use App\Collector\Http\BlockedException;
use App\Collector\Http\Fetcher;
use Carbon\CarbonImmutable;

/**
 * A site from the list that cannot be read automatically (bot protection, private data feed,
 * consent wall). Each run checks it once so the email can say why it had no results, and notices
 * when a site that used to block starts answering.
 */
final class UnavailableSource implements Source
{
    public function __construct(
        private readonly string $key,
        private readonly string $label,
        private readonly string $siteUrl,
        private readonly string $reason,                 // shown in the email, in Serbian
        private readonly string $status = SourceResult::BLOCKED,
        private readonly ?string $probeUrl = null,       // URL to check each run (null = don't check)
    ) {}

    public function key(): string { return $this->key; }
    public function label(): string { return $this->label; }
    public function url(): string { return $this->siteUrl; }

    public function collect(Fetcher $http, CarbonImmutable $since): SourceResult
    {
        if ($this->probeUrl) {
            try {
                $http->html($this->probeUrl);
            } catch (BlockedException $e) {
                \Illuminate\Support\Facades\Log::info("collector source {$this->key} blocked", ['e' => $e->getMessage()]);
                return SourceResult::failed(SourceResult::BLOCKED, $this->reason);
            }
        }
        return SourceResult::failed($this->status, $this->reason);
    }
}
