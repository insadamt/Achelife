<?php

// Batches derived snapshot writes without changing historical inputs or invoking per-row queries.
// Depends on already-validated Eloquent records and an enclosing replay transaction.

namespace App\Services\Progression;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PersistProgressionSnapshots
{
    public function execute(Collection $records): void
    {
        if ($records->isEmpty()) {
            return;
        }
        $table = $records->first()->getTable();
        foreach ($records->chunk(200) as $chunk) {
            $rows = $chunk->map(function ($record): array {
                $record->updated_at = now();

                return $record->getAttributes();
            })->all();
            DB::table($table)->upsert($rows, ['id'], ['streak_after', 'reward_multiplier', 'earned_sp', 'updated_at']);
        }
    }
}
