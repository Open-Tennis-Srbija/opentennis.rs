<?php

namespace App\Collector\Support;

use App\Collector\Http\Fetcher;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Names of the players on the ATP and WTA singles ranking lists.
 *   WTA: the WTA site's public ranking list (all ranked players).
 *   ATP: the ATP site does not allow automatic reading, so Tennis Explorer's copy of the ATP list is used.
 * Lists change weekly: a list is downloaded again when the saved copy is older than 6 days. If a site can't be
 * read, the last saved copy is used, so nobody loses category 10 because a site was down.
 * Saved in storage/app/rankings/{atp,wta}.json.
 */
final class Rankings
{
    private const MAX_AGE_DAYS = 6;

    /** @return array{atp: string[], wta: string[], notes: string[]} player names per list */
    public static function lists(Fetcher $http, bool $download = true): array
    {
        $notes = [];
        $out = [];
        foreach (['wta' => fn () => self::wta($http), 'atp' => fn () => self::atp($http)] as $list => $fetch) {
            $saved = self::saved($list);
            $fresh = $saved && $saved['fetched_at'] >= now()->subDays(self::MAX_AGE_DAYS)->toIso8601String();
            if ($download && ! $fresh) {
                try {
                    $names = $fetch();
                    if (count($names) > 500) { // a cut-off page is not a ranking list
                        Storage::put("rankings/{$list}.json", json_encode(['fetched_at' => now()->toIso8601String(), 'names' => $names], JSON_UNESCAPED_UNICODE));
                        $saved = ['fetched_at' => now()->toIso8601String(), 'names' => $names];
                    }
                } catch (Throwable $e) {
                    Log::info("rankings {$list} could not be read", ['e' => $e->getMessage()]);
                }
            }
            if (! $saved) {
                $notes[] = strtoupper($list) . ' ranking list could not be read and no saved copy exists.';
            }
            $out[$list] = $saved['names'] ?? [];
        }
        return $out + ['notes' => $notes];
    }

    /** "Elena Rybakina" ... */
    private static function wta(Fetcher $http): array
    {
        $names = [];
        for ($page = 0; $page < 40; $page++) {
            $rows = $http->json('https://api.wtatennis.com/tennis/players/ranked',
                ['page' => $page, 'pageSize' => 100, 'type' => 'rankSingles', 'sort' => 'asc', 'metric' => 'SINGLES']);
            if (! $rows) {
                break;
            }
            foreach ($rows as $r) {
                $names[] = trim(($r['player']['firstName'] ?? '') . ' ' . ($r['player']['lastName'] ?? ''));
            }
        }
        return array_values(array_unique(array_filter($names)));
    }

    /** "Sinner Jannik" ... (surname first, as Tennis Explorer writes it) */
    private static function atp(Fetcher $http): array
    {
        $names = [];
        for ($page = 1; $page <= 80; $page++) {
            $html = $http->html('https://www.tennisexplorer.com/ranking/atp-men/', ['page' => $page]);
            preg_match_all('#<td class="t-name"><a href="/player/[^"]+">([^<]+)</a>#', $html, $m);
            $new = array_diff(array_map(fn ($n) => trim(html_entity_decode($n, ENT_QUOTES, 'UTF-8')), $m[1]), $names);
            if (! $new) {
                break; // past the last page the site repeats it
            }
            array_push($names, ...$new);
        }
        return array_values(array_unique($names));
    }

    /** @return array{fetched_at: string, names: string[]}|null */
    private static function saved(string $list): ?array
    {
        $data = Storage::exists("rankings/{$list}.json") ? json_decode((string) Storage::get("rankings/{$list}.json"), true) : null;
        return is_array($data) && isset($data['names'], $data['fetched_at']) ? $data : null;
    }
}
