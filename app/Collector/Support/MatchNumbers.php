<?php

namespace App\Collector\Support;

use Illuminate\Support\Facades\DB;

/**
 * Match numbers follow the match date: #1 is the oldest match, the newest match has the highest
 * number, with no gaps. Matches on the same day keep their current order.
 */
final class MatchNumbers
{
    /**
     * Puts every match number in date order. With $apply false nothing is changed.
     *
     * @return array{total: int, out_of_order: int, changed: int}
     */
    public static function renumber(bool $apply = true): array
    {
        $rows = DB::table('tennis_matches')->orderBy('date')->orderBy('number')->orderBy('id')
            ->get(['id', 'number', 'date']);

        $outOfOrder = 0;
        $byNumber = $rows->sortBy(fn ($r) => [(int) $r->number, (int) $r->id])->values();
        foreach ($byNumber as $i => $r) {
            if ($i > 0 && $r->date < $byNumber[$i - 1]->date) {
                $outOfOrder++;
            }
        }

        $changes = [];
        foreach ($rows as $i => $r) {
            if ((int) $r->number !== $i + 1) {
                $changes[$r->id] = $i + 1;
            }
        }

        if ($apply && $changes) {
            DB::transaction(function () use ($changes) {
                foreach (array_chunk($changes, 500, true) as $chunk) {
                    $case = '';
                    foreach ($chunk as $id => $number) {
                        $case .= ' WHEN ' . (int) $id . ' THEN ' . (int) $number;
                    }
                    DB::update('UPDATE tennis_matches SET number = CASE id' . $case . ' END WHERE id IN (' . implode(',', array_keys($chunk)) . ')');
                }
            });
        }

        return ['total' => $rows->count(), 'out_of_order' => $outOfOrder, 'changed' => count($changes)];
    }
}
