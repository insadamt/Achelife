<?php

// Compares complete progression snapshots before and after rebuild, rolling back by default.
// Depends on the rebuild service and database transactions; repair is explicit and account locking belongs to the command.

namespace App\Services\Progression;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

class AuditAccountProgression
{
    private const TABLES = ['seasons', 'habits', 'habit_occurrences', 'diary_entries', 'diary_entry_mentions', 'tasks', 'objectives', 'violations'];

    public function __construct(private readonly RebuildAccountProgression $rebuild) {}

    public function execute(User $user, bool $repair = false): array
    {
        DB::beginTransaction();
        try {
            $before = $this->snapshot($user);
            $this->rebuild->execute($user);
            $after = $this->snapshot($user);
            $changed = [];
            foreach (self::TABLES as $table) {
                $changed[$table] = count(array_diff_assoc($after[$table], $before[$table])) + count(array_diff_key($before[$table], $after[$table]));
            }
            if ($repair) {
                DB::commit();
            } else {
                DB::rollBack();
            }

            return ['mode' => $repair ? 'repair' : 'audit', 'changed_rows' => $changed, 'consistent' => array_sum($changed) === 0];
        } catch (Throwable $exception) {
            DB::rollBack();
            throw $exception;
        }
    }

    private function snapshot(User $user): array
    {
        $snapshot = [];
        foreach (self::TABLES as $table) {
            $snapshot[$table] = [];
            $query = DB::table($table);
            if ($table === 'diary_entry_mentions') {
                $query->whereIn('diary_entry_id', $user->diaryEntries()->select('id'));
            } else {
                $query->where('user_id', $user->id);
            }
            foreach ($query->orderBy('id')->cursor() as $row) {
                $attributes = (array) $row;
                unset($attributes['updated_at']);
                $snapshot[$table][$row->id] = hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR));
            }
        }

        return $snapshot;
    }
}
