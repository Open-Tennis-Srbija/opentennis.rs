<?php

namespace App\Collector\Sources;

use App\Collector\Contracts\Source;
use App\Collector\Data\CollectedEvent;
use App\Collector\Data\CollectedMatch;
use App\Collector\Data\CollectedPlayer;
use App\Collector\Data\SourceResult;
use App\Collector\Http\Fetcher;
use App\Collector\Support\Names;
use App\Collector\Support\Score;
use Carbon\CarbonImmutable;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * vurt-veterani.com (Vojvođansko udruženje rekreativnih tenisera). The home page lists the season's
 * tournaments with a link to a PDF report; each report holds the draws, one column per round, with
 * every winner printed above the score. Singles are read; doubles only show surnames and are skipped.
 * Needs `pdftotext` (poppler-utils) on the server.
 */
final class VurtSource implements Source
{
    private const BASE = 'https://www.vurt-veterani.com/';

    public function key(): string { return 'vurt'; }
    public function label(): string { return 'VURT – Vojvođansko udruženje rekreativnih tenisera'; }
    public function url(): string { return self::BASE; }

    public function collect(Fetcher $http, CarbonImmutable $since): SourceResult
    {
        $pdftotext = (new ExecutableFinder())->find('pdftotext');
        $result = new SourceResult();
        $rows = $this->calendar($http->html(self::BASE), $since->year);
        $today = CarbonImmutable::today();
        $skippedDoubles = 0;

        foreach ($rows as $row) {
            if ($row['begin']->gt($today)) {
                if ($row['begin']->lte($today->addDays(60))) {
                    $result->events[] = $row['event'];
                }
                continue;
            }
            if ($row['end']->lt($since) || ! $row['report']) {
                continue;
            }
            if (! $pdftotext) {
                $result->status = SourceResult::NOT_CONFIGURED;
                $result->message = 'Na serveru nedostaje program za čitanje PDF dokumenata. Javite administratoru.';
                return $result;
            }
            $text = $this->pdfText($http, $row['report'], $pdftotext);
            if (preg_match('/Mesto:\s*([^\n]+)/u', $text, $mesto)) {
                $row['event'] = $row['event']->withCounty(trim($mesto[1]));
            }
            $skippedDoubles += $this->draws($result, $row, $text);
        }

        if ($skippedDoubles) {
            $result->notes[] = "{$skippedDoubles} mečeva u dublu nije dodato jer izveštaji navode samo prezimena igrača, pa ne znamo tačno o kome se radi.";
        }
        if (! $result->matches && ! $result->events && ! $result->skippedNotSerbian) {
            $result->status = SourceResult::EMPTY;
        }
        return $result;
    }

    /** @return array<array{begin: CarbonImmutable, end: CarbonImmutable, report: ?string, event: CollectedEvent}> */
    /** Season tabs (data-w-tab="2026", "2025", ...) from $fromYear on. */
    private function calendar(string $html, int $fromYear): array
    {
        preg_match_all('/data-w-tab="(\d{4})" class="w-tab-pane/', $html, $tabs, PREG_OFFSET_CAPTURE);
        $rows = [];
        foreach ($tabs[1] as $i => [$year, $offset]) {
            if ((int) $year < $fromYear) {
                continue;
            }
            $end = $tabs[0][$i + 1][1] ?? strlen($html);
            array_push($rows, ...$this->season(substr($html, $offset, $end - $offset), (int) $year));
        }
        return $rows;
    }

    private function season(string $pane, int $year): array
    {

        // Flatten to "cell | cell | ..." keeping link targets.
        $pane = preg_replace_callback('/<a [^>]*href="([^"]+)"[^>]*>(.*?)<\/a>/s', fn ($m) => ' [[' . strip_tags($m[2]) . '=>' . $m[1] . ']] ', $pane);
        $text = html_entity_decode(preg_replace('/<[^>]+>/', '|', $pane), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $cells = array_values(array_filter(array_map('trim', explode('|', $text)), fn ($c) => $c !== ''));

        $isDate = fn ($c) => (bool) preg_match('#^\d{1,2}(/\d{1,2})?\.\d{1,2}\.?$#', $c);
        $isStop = fn ($c) => $isDate($c) || in_array($c, ['Datum', 'Naziv'], true)
            || preg_match('/^(JANUAR|FEBRUAR|MART|APRIL|MAJ|JUN|JUL|AVGUST|SEPTEMBAR|OKTOBAR|NOVEMBAR|DECEMBAR)$/u', $c);

        $rows = [];
        foreach ($cells as $i => $cell) {
            if (! preg_match('#^(\d{1,2})(?:/(\d{1,2}))?\.(\d{1,2})\.?$#', $cell, $d)) {
                continue;
            }
            $name = $cells[$i + 1] ?? '';
            // A date followed by another date (or a header) is a row whose cells are still empty.
            if ($name === '' || $isStop($name) || $name === '/' || preg_match('/PRAZNIK|PAUZA/i', $name)
                || preg_match('/\[\[\s*OTKAZAN/iu', implode(' ', array_slice($cells, $i + 2, 3)))) {
                continue; // empty row, holiday, or cancelled
            }
            $organizer = ($cells[$i + 2] ?? '') !== '' && ! $isStop($cells[$i + 2]) ? $cells[$i + 2] : '';

            // Remaining cells: [report link] | courts ("4 šljaka") | director (name + phone) | address
            $report = null;
            $address = null;
            for ($j = $i + 3; $j <= $i + 6 && isset($cells[$j]) && ! $isStop($cells[$j]); $j++) {
                if (preg_match('/\[\[\s*Izve\S*\s*=>(https?:[^\]]+\.pdf)\]\]/iu', $cells[$j], $m)) {
                    $report = $m[1];
                } elseif (preg_match('/šljak|sljak|tvrd|beton|hard|teren/iu', $cells[$j])) {
                    $dir = $cells[$j + 1] ?? '';
                    $addr = $cells[$j + 2] ?? '';
                    if ($addr !== '' && ! $isStop($addr) && ! str_starts_with($addr, '[[')) {
                        $address = $addr;
                    } elseif ($dir !== '' && ! preg_match('/\d{3}/', $dir)) {
                        $address = $dir;
                    }
                    break;
                }
            }
            $begin = CarbonImmutable::create($year, (int) $d[3], (int) $d[1]);
            $end = $d[2] ? CarbonImmutable::create($year, (int) $d[3], (int) $d[2]) : $begin;
            if ($end->lt($begin)) {
                $end = $begin;
            }
            $county = null;
            if ($address) {
                $county = str_contains($address, ',') ? substr(strrchr($address, ','), 1) : $address;
                $county = trim(preg_replace('/\s*\d{3}\/?[\d\s\/-]+$/', '', $county));
            }
            $club = trim(preg_replace('/^(TK|TC|TS)\s*/u', '', trim($organizer, " \"”“")), " \"”“");

            $rows[] = [
                'begin' => $begin,
                'end' => $end,
                'report' => $report,
                'event' => new CollectedEvent(
                    name: Names::title($name) . ' ' . $year,
                    type: 'tournament',
                    dateBegin: $begin->toDateString(),
                    dateEnd: $end->toDateString(),
                    county: $county ?: null,
                    courtName: $club ?: null,
                    courtAddress: $address,
                    link: $report ?? self::BASE,
                    seriesName: 'VURT',
                    inSerbia: true,
                ),
            ];
        }
        return $rows;
    }

    private function pdfText(Fetcher $http, string $url, string $pdftotext): string
    {
        $res = $http->get($url);
        if (! $res->successful()) {
            return '';
        }
        $tmp = tempnam(sys_get_temp_dir(), 'vurt');
        file_put_contents($tmp, $res->body());
        $p = new Process([$pdftotext, '-layout', $tmp, '-']);
        $p->run();
        @unlink($tmp);
        return $p->isSuccessful() ? $p->getOutput() : '';
    }

    /**
     * Reads every bracket in a report. Returns the number of doubles matches skipped.
     * An entry is a name line (optionally followed by a score or BYE line). Entries are grouped into
     * round columns by their horizontal centre; a scored entry in round k won against the neighbouring
     * entry (just above or below) in round k-1 that has a different name.
     */
    private function draws(SourceResult $result, array $row, string $text): int
    {
        $doubles = 0;
        $sections = preg_split('/^\s*((?:SINGL|DUBL)[^\n]*)$/mu', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        for ($s = 1; $s < count($sections); $s += 2) {
            $title = trim($sections[$s]);
            $entries = $this->entries($sections[$s + 1] ?? '');
            $matches = $this->bracketMatches($entries);
            if (stripos($title, 'DUBL') === 0) {
                $doubles += count($matches);
                continue;
            }
            foreach ($matches as [$winner, $loser, $scoreText, $round]) {
                $sets = Score::parseSets($scoreText);
                if (! $sets) {
                    continue;
                }
                // Score is printed from the winner's side.
                $score = Score::fromSets($sets, true);
                if (! $score) {
                    continue;
                }
                $date = $round <= 1 ? $row['begin'] : $row['end'];
                $result->addMatch(new CollectedMatch(
                    event: $row['event'],
                    date: $date->toDateString(),
                    winners: [CollectedPlayer::fromLastFirst($winner, true)],
                    losers: [CollectedPlayer::fromLastFirst($loser, true)],
                    setScore: $score['set'],
                    gameScore: $score['games'],
                    sourceUrl: $row['report'],
                    county: $row['event']->county,
                    externalId: 'vurt:' . $row['report'] . ':' . $title . ':' . mb_strtolower($winner) . '|' . mb_strtolower($loser),
                ));
            }
        }
        return $doubles;
    }

    /** @return array<array{name: string, x: float, y: int, score: ?string, bye: bool}> */
    private function entries(string $block): array
    {
        $lines = explode("\n", $block);
        $out = [];
        foreach ($lines as $y => $line) {
            $t = trim($line);
            if ($t === '' || preg_match('/^(BYE|\d)/u', $t) || preg_match('/www\.|Datum:|Mesto:/u', $t)) {
                continue;
            }
            if (! preg_match('/\p{L}/u', $t)) {
                continue;
            }
            $indent = mb_strlen($line) - mb_strlen(ltrim($line));
            $x = $indent + mb_strlen($t) / 2;
            $score = null;
            $bye = false;
            for ($k = $y + 1; $k <= $y + 2 && isset($lines[$k]); $k++) {
                $n = trim($lines[$k]);
                if ($n === '') {
                    continue;
                }
                if (strtoupper($n) === 'BYE') {
                    $bye = true;
                } elseif (preg_match('/^\d+\s*[:\-]\s*\d+/', $n)) {
                    $score = $n;
                }
                break;
            }
            $out[] = ['name' => $t, 'x' => $x, 'y' => $y, 'score' => $score, 'bye' => $bye];
        }
        // Cluster centres into columns.
        $xs = array_unique(array_map(fn ($e) => (int) round($e['x']), $out));
        sort($xs);
        $cols = [];
        foreach ($xs as $x) {
            if (! $cols || $x - end($cols) > 8) {
                $cols[] = $x;
            }
        }
        foreach ($out as &$e) {
            $best = 0;
            foreach ($cols as $i => $c) {
                if (abs($e['x'] - $c) < abs($e['x'] - $cols[$best])) {
                    $best = $i;
                }
            }
            $e['col'] = $best;
        }
        return $out;
    }

    /** @return array<array{0: string, 1: string, 2: string, 3: int}> winner, loser, score, round */
    private function bracketMatches(array $entries): array
    {
        $byCol = [];
        foreach ($entries as $e) {
            $byCol[$e['col']][] = $e;
        }
        $matches = [];
        foreach ($entries as $e) {
            if (! $e['score'] || $e['col'] === 0 || empty($byCol[$e['col'] - 1])) {
                continue;
            }
            $above = $below = null;
            foreach ($byCol[$e['col'] - 1] as $f) {
                if ($f['y'] < $e['y'] && (! $above || $f['y'] > $above['y'])) {
                    $above = $f;
                }
                if ($f['y'] > $e['y'] && (! $below || $f['y'] < $below['y'])) {
                    $below = $f;
                }
            }
            if (! $above || ! $below) {
                continue;
            }
            $key = Names::key($e['name']);
            if (Names::key($above['name']) === $key && Names::key($below['name']) !== $key) {
                $matches[] = [$e['name'], $below['name'], $e['score'], $e['col']];
            } elseif (Names::key($below['name']) === $key && Names::key($above['name']) !== $key) {
                $matches[] = [$e['name'], $above['name'], $e['score'], $e['col']];
            }
        }
        return $matches;
    }
}
