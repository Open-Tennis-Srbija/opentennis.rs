<?php

namespace App\Collector;

use App\Collector\Data\CollectedEvent;
use App\Collector\Data\CollectedMatch;
use App\Collector\Data\CollectedPlayer;
use App\Collector\Support\Countries;
use App\Collector\Support\Names;
use App\Collector\Support\SerbianTowns;
use App\Collector\Support\TournamentNames;
use App\Http\Controllers\TenisMatchController;
use App\Models\Court;
use App\Models\League;
use App\Models\Player;
use App\Models\TennisMatch;
use App\Models\TournamentSeries;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Writes collected items into the site's tables, reusing existing tournaments,
 * courts and players, skipping duplicates, and scoring matches exactly like the
 * admin CSV import (TenisMatchController::importMatches / importDoubles).
 */
final class Importer
{
    private const STOP_WORDS = ['itf', 'mt', 'open', 'turnir', 'liga', 'kup', 'cup', 'memorijal', 'masters', 'serija',
        'tk', 'tc', 'teniski', 'tenis', 'tennis', 'klub', 'club', 'the', 'of', 'i', 'and', 'tournament', 'championship',
        'trophy', 'grand', 'prix', 'w15', 'w35', 'w50', 'w75', 'w100', 'm15', 'm25', 'j30', 'j60', 'j100'];

    /** @var array<string, League> leagues created during this run, by event key */
    private array $createdEvents = [];

    /** Set for big runs: ranks are recalculated once at the end (Collector) instead of after every match. */
    public bool $deferRanks = false;

    public function __construct(
        private readonly int $runId,
        private readonly bool $dryRun,
        private readonly Report $report,
    ) {}

    /** Adds a match unless it is a duplicate. Returns true when it was added. */
    public function importMatch(string $source, CollectedMatch $m): bool
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $m->date, $d) || (int) $d[1] < 1990 || ! checkdate((int) $d[2], (int) $d[3], (int) $d[1])) {
            $this->report->note($source, 'Nismo dodali ovaj meč jer izvor ne navodi ispravan datum. Ako znate kada je odigran, unesite ga ručno: ' . $m->describe());
            return false;
        }
        $key = $m->externalKey();
        if ($this->alreadyImported($source, 'match', $key)) {
            $this->report->duplicate($source);
            return false;
        }

        $players = [];
        foreach (['winner' => $m->winners, 'loser' => $m->losers] as $team => $list) {
            foreach ($list as $p) {
                $found = $this->findPlayer($p);
                if (! $found) {
                    $this->report->note($source, 'Nismo dodali ovaj meč jer izvor navodi samo inicijal imena (' . $p->fullName() . '), pa ne možemo sigurno znati o kom igraču se radi. Ako znate, unesite meč ručno: ' . $m->describe());
                    return false;
                }
                $players[] = [$team, $found];
            }
        }

        // User's rule: same tournament + same players + same score + same date = duplicate.
        // Sites name the same tournament differently, so the same players with the same score on the
        // same day count as a duplicate in any tournament. Checked before a tournament is created.
        if ($this->isDuplicate(null, $players, $m)) {
            $this->report->duplicate($source);
            if (! $this->dryRun) {
                $this->remember($source, 'match', $key, null, 'linked', $m->sourceUrl);
            }
            return false;
        }

        [$league] = $this->resolveEvent($source, $m->event, $m->date);
        if ($league?->id && $this->isDuplicate($league->id, $players, $m)) {
            $this->report->duplicate($source);
            if (! $this->dryRun) {
                $this->remember($source, 'match', $key, null, 'linked', $m->sourceUrl);
            }
            return false;
        }

        if ($this->dryRun) {
            foreach ($players as [, $p]) {
                $name = $p->first_name . ' ' . $p->last_name;
                if (! $p->exists && ! in_array($name, array_column($this->report->sources[$source]['players'], 'name'), true)) {
                    $this->report->player($source, $name, '(novi)');
                }
            }
            $this->report->match($source, $m, $league?->name ?? $m->event->name, null);
            return true;
        }

        $match = DB::transaction(function () use ($source, $m, $league, $players, $key) {
            return $this->record($source, $m, $league, $players, $key);
        });

        $this->report->match($source, $m, $league->name, url('/mec-id/' . $match->id));
        return true;
    }

    /** Adds a tournament/league that has no matches yet (e.g. from a calendar). */
    public function importEvent(string $source, CollectedEvent $e): void
    {
        $this->resolveEvent($source, $e, $e->dateBegin);
    }

    // ------------------------------------------------------------------ events

    /** @return array{0: ?League, 1: bool} the league (null only in dry-run when it would be created) and whether it is new */
    private function resolveEvent(string $source, CollectedEvent $e, ?string $matchDate): array
    {
        $year = $e->dateBegin ? (int) substr($e->dateBegin, 0, 4) : ($matchDate ? (int) substr($matchDate, 0, 4) : null);
        $e = $e->withName(TournamentNames::canonical($source, $e->name, $e->county, $year ?: null));
        if (isset($this->createdEvents[$e->key()])) {
            return [$this->createdEvents[$e->key()], false];
        }

        $existing = $this->findLeague($e, $matchDate);
        if ($existing) {
            $this->createdEvents[$e->key()] = $existing; // cache for the rest of the run
            return [$existing, false];
        }

        $valid = fn (?string $d) => $d && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $p) && (int) $p[1] >= 1990 && checkdate((int) $p[2], (int) $p[3], (int) $p[1]);
        $begin = $valid($e->dateBegin) ? $e->dateBegin : ($valid($matchDate) ? $matchDate : now()->toDateString());
        $end = $valid($e->dateEnd) && $e->dateEnd >= $begin ? $e->dateEnd : $begin;

        if ($this->dryRun) {
            $this->report->event($source, $e, null, $begin);
            $fake = new League(['name' => $e->name]);
            $this->createdEvents[$e->key()] = $fake;
            return [$fake, true];
        }

        $e = $e->withCounty($this->countyFor($e)) ;
        $court = $this->resolveCourt($source, $e);
        $league = new League();
        $league->name = $e->name;
        $league->link = $e->link ?? '';
        $league->uri = $this->uniqueUri(Str::slug($e->name));
        $league->county = $e->county ?: '?';
        $league->court_id = $court?->id ?? 1;
        $league->date_begin = $begin;
        $league->date_end = $end;
        $league->type = $e->type === 'league' ? 'league' : 'tournament';
        if ($series = $e->seriesName ?? TournamentNames::series($e->name)) {
            $league->tournament_series_id = TournamentSeries::where('name', $series)->value('id');
        }
        $this->mark($league, $source);
        $league->save();

        $this->remember($source, 'league', sha1($e->key()), $league->id, 'created', $e->link);
        $this->report->event($source, $e, url('/' . $league->uri), $begin);
        $this->createdEvents[$e->key()] = $league;
        return [$league, true];
    }

    private function findLeague(CollectedEvent $e, ?string $matchDate): ?League
    {
        $nameKey = Names::key($e->name);
        $link = $e->link ? rtrim(strtolower($e->link), '/') : null;
        $host = $link ? parse_url($link, PHP_URL_HOST) : null;
        $date = $e->dateBegin ?? $matchDate;
        $tokens = $this->tokens($e->name);

        $candidates = [];
        foreach (League::where('id', '>', 1)->get() as $l) {
            $otherLink = $l->link ? rtrim(strtolower($l->link), '/') : null;
            if ($link && $otherLink === $link) {
                $candidates[] = [3, 1, $l->matches()->count(), -$l->id, $l];
                continue;
            }
            // Two different pages on the same site are two different tournaments.
            if ($host && $otherLink && parse_url($otherLink, PHP_URL_HOST) === $host) {
                continue;
            }
            $near = fn (int $days) => ! $date || ! $l->date_begin || $this->withinDates($l, $date, $days);
            $score = 0;
            // Weekly events share a name ("OP Beograda U12 M 2026", "ITF W15 Monastir 2026"): a tournament
            // must be within a few days; a league runs for months.
            if (Names::key($l->name) === $nameKey && $near($e->type === 'league' ? 10 : 2)) {
                $score = 2;
            } elseif ($date && $l->date_begin && $tokens && $near(3) && $this->similarNames($tokens, $this->tokens($l->name), $e->county, $l->county)) {
                $score = 1;
            }
            if ($score > 0) {
                $inside = $date && $l->date_begin && $this->withinDates($l, $date, 0) ? 1 : 0; // the week it was played
                $candidates[] = [$score, $inside, $l->matches()->count(), -$l->id, $l];
            }
        }
        if (! $candidates) {
            return null;
        }
        rsort($candidates);
        return $candidates[0][4];
    }

    /** Date inside the league's dates, give or take $days. */
    private function withinDates(League $l, string $date, int $days): bool
    {
        $begin = $l->date_begin->copy()->subDays($days)->toDateString();
        $endBase = $l->date_end && $l->date_end->gt($l->date_begin) ? $l->date_end : $l->date_begin;
        $end = $endBase->copy()->addDays($days)->toDateString();
        return $date >= $begin && $date <= $end;
    }

    /**
     * Same tournament under different names: "Sharm El Sheikh 22 ITF" = "W15 Sharm ElSheikh",
     * "Angers 125" = "Open In Arte Angers Loire - Angers". Event numbers must agree when both
     * names have one ("Heraklion 11" != "Heraklion 13").
     */
    private function similarNames(array $a, array $b, ?string $countyA, ?string $countyB): bool
    {
        $numA = array_filter($a, 'ctype_digit');
        $numB = array_filter($b, 'ctype_digit');
        if ($numA && $numB && ! array_intersect($numA, $numB)) {
            return false;
        }
        $wordsA = array_values(array_diff($a, $numA));
        $wordsB = array_values(array_diff($b, $numB));
        if (! $wordsA || ! $wordsB) {
            return false;
        }
        // A name that is only the town ("ITF MT200 Beograd" -> "beograd") is not the same tournament as one with
        // a name of its own in that town ("OP Beograda U14 Gazela TK"), even though "beograd" is inside it.
        $townWords = array_filter(explode(' ', Names::key(implode(' ', array_filter([$countyA, $countyB], fn ($c) => $c && $c !== '?')))),
            fn ($w) => strlen($w) >= 4);
        $onlyTown = fn (array $words) => $townWords && ! array_filter($words, function ($w) use ($townWords) {
            foreach ($townWords as $t) {
                if (str_starts_with($w, $t) && strlen($w) - strlen($t) <= 2) {
                    return false; // "beograd", "beograda"
                }
            }
            return true;
        });
        if ($onlyTown($wordsA) !== $onlyTown($wordsB)) {
            return false;
        }
        $common = count(array_intersect($wordsA, $wordsB));
        $union = count(array_unique([...$wordsA, ...$wordsB]));
        if ($common / $union >= 0.4) {
            return true;
        }
        $sameCounty = $countyA && $countyB && $countyB !== '?' && Names::key($countyA) === Names::key($countyB);
        if (! $sameCounty) {
            return false;
        }
        if ($common > 0 && $common === min(count($wordsA), count($wordsB))) {
            return true;
        }
        $ca = implode('', $wordsA);
        $cb = implode('', $wordsB);
        $short = strlen($ca) <= strlen($cb) ? $ca : $cb;
        $long = $short === $ca ? $cb : $ca;
        return strlen($short) >= 5 && str_contains($long, $short);
    }

    private function tokens(string $name): array
    {
        $words = explode(' ', Names::key($name));
        $words = array_filter($words, fn ($w) => $w !== '' && ! in_array($w, self::STOP_WORDS, true)
            && ! preg_match('/^(19|20)\d\d$/', $w)          // years
            && ! preg_match('/^(mt)?\d{3,}$/', $w)           // 125, 250, MT200...
            && (strlen($w) > 1 || ctype_digit($w)));          // keep event numbers like "2"
        return array_values(array_unique($words));
    }

    private function uniqueUri(string $base): string
    {
        $base = $base ?: 'turnir';
        $uri = $base;
        $i = 1;
        while (League::where('uri', $uri)->exists() || Player::where('uri', $uri)->exists()) {
            $uri = $base . '-' . $i++;
        }
        return $uri;
    }

    /** @var array<string, ?string> */
    private array $counties = [];

    /**
     * Opština for an event: a Serbian municipality or, abroad, the country, spelled as in the site's
     * location list (resources/js/assets/regions_serbia.json).
     */
    private function countyFor(CollectedEvent $e, ?string $given = null): ?string
    {
        $key = $e->key() . '|' . $given;
        if (array_key_exists($key, $this->counties)) {
            return $this->counties[$key];
        }
        $county = null;
        foreach (array_filter([$given, $e->county]) as $c) {
            $county = SerbianTowns::match($c)
                ?? (in_array($c, Countries::allNames(), true) ? $c : null)
                ?? Countries::fromEnglish($c)
                ?? SerbianTowns::find($c);
            if ($county) {
                break;
            }
        }
        if (! $county && ($e->inSerbia || ! $e->county)) {
            $county = SerbianTowns::find($e->name, $e->courtAddress, $e->courtName);
        }
        if (! $county && $e->inSerbia) {
            $county = null; // in Serbia but town unknown: leave empty rather than guess
        }
        return $this->counties[$key] = $county;
    }

    // ------------------------------------------------------------------ courts

    private function resolveCourt(string $source, CollectedEvent $e): ?Court
    {
        if (! $e->courtName) {
            return null;
        }
        $key = $this->courtKey($e->courtName, $e->county);
        if ($key === '') {
            return null;
        }
        $best = null;
        foreach (Court::where('id', '>', 1)->get() as $c) {
            $ck = $this->courtKey($c->name, $c->county);
            if ($ck === '') {
                continue;
            }
            $countyOk = ! $e->county || ! $c->county || Names::key($c->county) === Names::key($e->county);
            if ($ck === $key || ($countyOk && strlen($ck) >= 4 && strlen($key) >= 4 && (str_contains($ck, $key) || str_contains($key, $ck)))) {
                $best = $best ?? $c;
                if ($ck === $key) {
                    $best = $c;
                    break;
                }
            }
        }
        if ($best) {
            return $best;
        }

        $court = new Court();
        $court->name = Names::stripEmoji($e->courtName);
        $court->link = '';
        $court->uri = Str::slug($e->courtName);
        $court->county = $e->county;
        $court->phone = $e->courtPhone;
        $this->mark($court, $source);
        $court->save();

        $this->remember($source, 'court', sha1($key . '|' . $e->county), $court->id, 'created', $e->link);
        $this->report->court($source, $court->name, url('/tereni/' . $court->uri));
        return $court;
    }

    /**
     * Court name without generic words, so "Byford CC" = "Byford Country Club", "Lokomotiva TK" = "TK Lokomotiva",
     * "TC PopCOURT" = "Pop Court".
     */
    private function courtKey(string $name, ?string $county = null): string
    {
        $generic = ['tk', 'tc', 'sc', 'sk', 'cc', 'ta', 'ts', 'tsc', 'teniski', 'tenis', 'tennis', 'klub', 'club',
            'country', 'centar', 'center', 'centre', 'sportski', 'sports', 'sport', 'akademija', 'academy', 'udruzenje', 'drustvo'];
        // Also ignore the town ("Elita Inđija" = "Elita 2018" in Inđija), years/numbers and word order
        // ("OTK Beograd" = "Beograd OTK").
        $town = $county ? explode(' ', Names::key($county)) : [];
        $words = array_filter(explode(' ', Names::key($name)), fn ($w) => $w !== '' && ! in_array($w, $generic, true)
            && ! ctype_digit($w) && ! in_array($w, $town, true));
        if (! $words) {
            // Name was only the town ("Beograd OTK" in Beograd -> keep the town so it isn't empty).
            $words = array_filter(explode(' ', Names::key($name)), fn ($w) => $w !== '' && ! in_array($w, $generic, true) && ! ctype_digit($w));
        }
        sort($words);
        return preg_replace('/[^a-z0-9]/', '', implode('', $words));
    }

    // ------------------------------------------------------------------ players

    /** @var array<string, int[]>|null name key => player ids, both name orders */
    private ?array $playerIndex = null;

    /** @var array<int, int> player id => number of matches */
    private array $matchCounts = [];

    /** @var array<string, Player> players not yet saved, so one new person isn't created twice in a run */
    private array $pendingPlayers = [];

    /**
     * Existing player whenever one matches, otherwise an unsaved new one (saved later in record()).
     * Matching ignores case, accents (Đ = Dj), punctuation and first/last name order. When several
     * players share the name, the one with the most matches is used.
     */
    private function findPlayer(CollectedPlayer $p): ?Player
    {
        if ($this->playerIndex === null) {
            $this->playerIndex = [];
            $this->matchCounts = DB::table('match_players')->select('player_id', DB::raw('count(*) as n'))
                ->groupBy('player_id')->pluck('n', 'player_id')->map(fn ($n) => (int) $n)->all();
            foreach (Player::all(['id', 'first_name', 'last_name']) as $pl) {
                $this->indexPlayer($pl->id, $pl->first_name, $pl->last_name);
            }
        }
        $key = Names::key($p->firstName . ' ' . $p->lastName);
        $alt = Names::key($p->lastName . ' ' . $p->firstName);
        $ids = array_unique([...($this->playerIndex[$key] ?? []), ...($this->playerIndex[$alt] ?? [])]);
        if ($ids) {
            usort($ids, fn ($a, $b) => [$this->matchCounts[$b] ?? 0, $a] <=> [$this->matchCounts[$a] ?? 0, $b]);
            return Player::findOrFail($ids[0]);
        }
        // "N. Djokovic": use the existing player only when exactly one has that surname and initial.
        if (preg_match('/^(\p{L})\.?$/u', $p->firstName, $ini)) {
            $initial = Names::key($ini[1]);
            $matches = array_values(array_filter($this->initials[Names::key($p->lastName)] ?? [], fn ($x) => str_starts_with($x[1], $initial)));
            return count($matches) === 1 ? Player::find($matches[0][0]) : null;
        }
        return $this->pendingPlayers[$key] ??= new Player(['first_name' => $p->firstName, 'last_name' => $p->lastName]);
    }

    /** @var array<string, array<array{0:int,1:string}>> surname key => [player id, first name key] */
    private array $initials = [];

    private function indexPlayer(int $id, string $first, string $last): void
    {
        $this->initials[Names::key($last)][] = [$id, Names::key($first)];
        foreach ([$first . ' ' . $last, $last . ' ' . $first] as $n) {
            $k = Names::key($n);
            if ($k !== '' && ! in_array($id, $this->playerIndex[$k] ?? [], true)) {
                $this->playerIndex[$k][] = $id;
            }
        }
    }

    private function playerUri(string $first, string $last): string
    {
        return strtolower(\Helper::formatName($first)) . '-' . strtolower(\Helper::formatName($last));
    }

    // ------------------------------------------------------------------ matches

    /** @param array<array{0:string,1:Player}> $players */
    private function isDuplicate(?int $leagueId, array $players, CollectedMatch $m): bool
    {
        foreach ($players as [, $p]) {
            if (! $p->exists) {
                return false; // a new player can't have played an existing match
            }
        }
        $winnerIds = collect($players)->filter(fn ($x) => $x[0] === 'winner')->map(fn ($x) => $x[1]->id)->sort()->values()->all();
        $loserIds = collect($players)->filter(fn ($x) => $x[0] === 'loser')->map(fn ($x) => $x[1]->id)->sort()->values()->all();
        $wantScore = $this->scoreKey($m->gameScore);

        $candidates = TennisMatch::query()
            ->when($leagueId, fn ($q) => $q->where('league_id', $leagueId))
            // "Same date", allowing one day either side because sources in different time zones
            // can disagree by a day about when a match was played.
            ->whereBetween('date', [
                \Carbon\Carbon::parse($m->date)->subDay()->toDateString(),
                \Carbon\Carbon::parse($m->date)->addDay()->toDateString(),
            ])
            ->whereHas('players', fn ($q) => $q->whereIn('players.id', [...$winnerIds, ...$loserIds]))
            ->get();

        foreach ($candidates as $c) {
            $ids = $c->players()->get()->map(fn ($p) => $p->id)->sort()->values()->all();
            $all = collect([...$winnerIds, ...$loserIds])->sort()->values()->all();
            if ($ids === $all && ($this->scoreKey((string) $c->game_score) === $wantScore || $this->scoreKey((string) $c->game_score) === $this->scoreKey($this->flip($m->gameScore)))) {
                return true;
            }
        }
        return false;
    }

    private function scoreKey(string $s): string
    {
        return preg_replace('/\(\d+\)|[^0-9:,]/', '', str_replace(['-', ' '], [':', ''], $s));
    }

    private function flip(string $games): string
    {
        return implode(',', array_map(function ($set) {
            $p = explode(':', $set);
            return count($p) === 2 ? "{$p[1]}:{$p[0]}" : $set;
        }, explode(',', $games)));
    }

    /** Same steps as TenisMatchController::importMatches / importDoubles. */
    private function record(string $source, CollectedMatch $m, League $league, array $players, string $key): TennisMatch
    {
        // Tournaments created by the collector follow their matches' dates (volunteers' rows are left alone).
        if (DB::table('collector_items')->where(['record_type' => 'league', 'record_id' => $league->id, 'action' => 'created'])->exists()) {
            if ($league->date_begin && $m->date < $league->date_begin->toDateString()) {
                $league->date_begin = $m->date;
            }
            if (! $league->date_end || $m->date > $league->date_end->toDateString()) {
                $league->date_end = $m->date;
            }
            $league->save();
        }

        $match = new TennisMatch();
        $match->court_id = $league->court_id ?: 1;
        $match->league_id = $league->id;
        $match->date = $m->date;
        $match->set_score = $m->setScore;
        $match->game_score = $m->gameScore;
        $match->county = $this->countyFor($m->event, $m->county) ?? ($league->county !== '?' ? $league->county : null);
        $match->winner_point_gain = 0;
        $match->loser_point_gain = 0;
        $this->mark($match, $source);
        $match->save();

        // Chronological numbering, shifting later matches (TenisMatchController.php:346-368).
        $later = TennisMatch::where('date', '>', $match->date)
            ->orWhere(fn ($q) => $q->where('date', '=', $match->date)->where('created_at', '>', $match->created_at))
            ->orderBy('number')
            ->first();
        if (! $later) {
            $match->number = (TennisMatch::max('number') ?? 0) + 1;
        } else {
            $match->number = $later->number;
            TennisMatch::where('number', '>=', $later->number)->where('id', '!=', $match->id)->increment('number');
        }

        $newPlayers = 0;
        foreach ($players as [$team, $player]) {
            if (! $player->exists) {
                $player->uri = $this->uniquePlayerUri($player->first_name, $player->last_name);
                $this->mark($player, $source);
                $player->save();
                $newPlayers++;
                unset($this->pendingPlayers[Names::key($player->first_name . ' ' . $player->last_name)]);
                $this->indexPlayer($player->id, $player->first_name, $player->last_name);
                $this->remember($source, 'player', sha1($player->uri), $player->id, 'created', $m->sourceUrl);
                $this->report->player($source, $player->first_name . ' ' . $player->last_name, url('/' . $player->uri));
            }
            $match->players()->attach($player->id, ['team' => $team]);
        }
        $match->save();

        [$wg, $lg] = \NikolaAlgoV1::getMatchEloGains($match);
        $match->winner_point_gain = $wg;
        $match->loser_point_gain = $lg;
        $match->save();

        $winners = $match->winners()->get();
        $losers = $match->losers()->get();
        $share = $m->isDoubles() ? 2 : 1;
        // Doubles split the gain between partners; rounded the same way in collector:undo so undo is exact.
        foreach ($winners as $p) {
            $p->points += (int) round($wg / $share);
            $p->save();
        }
        foreach ($losers as $p) {
            $p->points += (int) round($lg / $share);
            $p->save();
        }

        if (! $this->deferRanks) {
            \Helpers::UpdateRanks();
        }
        if ($m->isDoubles()) {
            \Helpers::UpdatePlayerChartsDouble($winners[0], $losers[0], $match);
            \Helpers::UpdatePlayerChartsDouble($winners[1], $losers[1], $match);
        } else {
            \Helpers::UpdatePlayerCharts($winners[0], $losers[0], $match);
        }
        \Helpers::UpdateStatsChart($newPlayers, $wg + $lg, $match->date);

        $this->remember($source, 'match', $key, $match->id, 'created', $m->sourceUrl);
        return $match;
    }

    /**
     * "first-last" with exactly one hyphen (match pages split their address on hyphens), and a bare
     * number on clashes like the rest of the site: "milan-stojic", "milan-stojic0", "alex-deminaur".
     */
    private function uniquePlayerUri(string $first, string $last): string
    {
        $part = fn (string $s) => preg_replace('/[^a-z0-9]+/', '', strtolower(Str::ascii(\Helper::formatName($s))));
        $base = trim($part($first) . '-' . $part($last), '-') ?: 'igrac';
        $uri = $base;
        $i = 0;
        while (Player::where('uri', $uri)->exists() || League::where('uri', $uri)->exists()) {
            $uri = $base . $i++;
        }
        return $uri;
    }

    // ------------------------------------------------------------------ provenance

    /** Marks a row as automatically imported (see collector:cleanup). */
    private function mark(\Illuminate\Database\Eloquent\Model $row, string $source): void
    {
        $row->import_source = $source;
        $row->import_run_id = $this->runId;
    }

    private function alreadyImported(string $source, string $type, string $key): bool
    {
        return DB::table('collector_items')->where(['source' => $source, 'record_type' => $type, 'external_key' => $key])->exists();
    }

    private function remember(string $source, string $type, string $key, ?int $id, string $action, ?string $url): void
    {
        DB::table('collector_items')->insertOrIgnore([
            'collector_run_id' => $this->runId,
            'source' => $source,
            'external_key' => $key,
            'record_type' => $type,
            'record_id' => $id,
            'action' => $action,
            'source_url' => $url ? mb_substr($url, 0, 512) : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
