<?php

namespace App\Collector\Sources;

use App\Collector\Contracts\Source;
use App\Collector\Data\CollectedEvent;
use App\Collector\Data\CollectedMatch;
use App\Collector\Data\CollectedPlayer;
use App\Collector\Data\SourceResult;
use App\Collector\Http\Fetcher;
use App\Collector\Support\Pdf;
use App\Collector\Support\Score;
use App\Collector\Support\TssResults;
use Carbon\CarbonImmutable;

/**
 * News/report pages of Serbian tennis federations (WordPress-style article lists). New articles since
 * the start date are opened; result PDFs they link to are parsed when they are federation result
 * sheets (see TssResults). Articles without readable results are listed in the email.
 */
final class FederationNewsSource implements Source
{
    public function __construct(
        private readonly string $key,
        private readonly string $label,
        private readonly string $listUrl,
        private readonly string $articlePattern, // regex matching article URLs on the list page
        private readonly ?string $county = null,
    ) {}

    public function key(): string { return $this->key; }
    public function label(): string { return $this->label; }
    public function url(): string { return $this->listUrl; }

    public function collect(Fetcher $http, CarbonImmutable $since): SourceResult
    {
        $result = new SourceResult();
        // Newest articles first; for an older start date keep paging back (WordPress /page/N/).
        $articles = [];
        for ($page = 1; $page <= 40; $page++) {
            $url = $page === 1 ? $this->listUrl : rtrim($this->listUrl, '/') . '/page/' . $page . '/';
            try {
                $list = $http->html($url);
            } catch (\App\Collector\Http\BlockedException $e) {
                if ($page === 1) {
                    throw $e;
                }
                break; // no more pages
            }
            preg_match_all('#href="(' . $this->articlePattern . ')"#u', $list, $m);
            $new = array_diff(array_unique($m[1]), $articles);
            if (! $new) {
                break;
            }
            array_push($articles, ...$new);
            // Daily runs only need the first page; stop paging once the window is clearly covered.
            if ($since->gte(CarbonImmutable::today()->subDays(31)) || count($articles) >= 400) {
                break;
            }
            if (preg_match_all('#(?:datetime|published_time)["\']?\s*(?:=|content=)\s*["\'](\d{4}-\d{2}-\d{2})#', $list, $d) && $d[1] && min($d[1]) < $since->toDateString()) {
                break;
            }
        }
        $unreadable = [];
        $read = 0;

        foreach ($articles as $url) {
            $html = $http->html(html_entity_decode($url));
            $published = $this->published($html, $url);
            if (! $published || $published->lt($since)) {
                continue; // older than the window, or a page without a date (menu pages, not articles)
            }
            $read++;
            $title = preg_match('#<title>([^<|–-]+)#u', $html, $t) ? trim(html_entity_decode($t[1], ENT_QUOTES, 'UTF-8')) : $url;
            preg_match_all('#href="([^"]+\.pdf)"#i', $html, $pdfs);
            $found = 0;
            foreach (array_unique($pdfs[1]) as $pdf) {
                if (preg_match('/kalendar|pravilnik|bilten|propozicij|formular|potvrd/i', $pdf)) {
                    continue;
                }
                $found += $this->resultsPdf($http, $result, html_entity_decode($pdf));
            }
            if (! $found) {
                $unreadable[] = $title;
            }
        }

        if ($unreadable) {
            $result->notes[] = 'Ovi novi članci nemaju rezultate u obliku koji možemo automatski da pročitamo, pa ih treba pogledati ručno: ' . implode('; ', array_slice($unreadable, 0, 8)) . '.';
        }
        if (! Pdf::available() && $read) {
            $result->notes[] = 'Rezultati u PDF dokumentima nisu pročitani jer na serveru nedostaje potreban program. Javite administratoru.';
        }
        if (! $result->matches && ! $result->skippedNotSerbian) {
            $result->status = SourceResult::EMPTY;
        }
        return $result;
    }

    /** Returns the number of matches read from one PDF. */
    private function resultsPdf(Fetcher $http, SourceResult $result, string $url): int
    {
        $rows = TssResults::parse(Pdf::text($http, $url));
        $n = 0;
        foreach ($rows as $r) {
            $sets = Score::parseSets($r['score']);
            $score = $sets ? Score::fromSets($sets, $r['winnerIsA']) : null;
            if (! $score || count($r['a']) !== count($r['b']) || count($r['a']) > 2) {
                continue;
            }
            $year = substr($r['date'], 0, 4);
            $event = new CollectedEvent(
                name: $r['title'] . (str_contains($r['title'], $year) ? '' : ' ' . $year),
                type: 'tournament',
                dateBegin: $r['date'],
                county: $this->county,
                courtName: $r['club'],
                link: $url,
                inSerbia: true,
            );
            $a = array_map(fn ($x) => CollectedPlayer::fromFirstLast($x, true), $r['a']);
            $b = array_map(fn ($x) => CollectedPlayer::fromFirstLast($x, true), $r['b']);
            $result->addMatch(new CollectedMatch(
                event: $event,
                date: $r['date'],
                winners: $score['winnerIsA'] ? $a : $b,
                losers: $score['winnerIsA'] ? $b : $a,
                setScore: $score['set'],
                gameScore: $score['games'],
                sourceUrl: $url,
                county: $this->county,
                externalId: $this->key . ':' . $url . ':' . $r['date'] . ':' . mb_strtolower(implode('|', [...$r['a'], ...$r['b']])),
            ));
            $n++;
        }
        return $n;
    }

    private function published(string $html, string $url): ?CarbonImmutable
    {
        if (preg_match('#(?:article:published_time|datePublished)["\']?\s*(?:content=|:)\s*["\'](\d{4}-\d{2}-\d{2})#', $html, $m)
            || preg_match('#<time[^>]+datetime="(\d{4}-\d{2}-\d{2})#', $html, $m)) {
            return CarbonImmutable::parse($m[1]);
        }
        if (preg_match('#(\d{2})-(\d{2})-(20\d{2})/?$#', $url, $m)) {
            return CarbonImmutable::create((int) $m[3], (int) $m[2], (int) $m[1]);
        }
        return null;
    }
}
