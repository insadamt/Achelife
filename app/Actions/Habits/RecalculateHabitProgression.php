<?php

// Replays Habit snapshots until a stable Season boundary; depends on stored rules, batched writes, and source-total reconciliation.

namespace App\Actions\Habits;

use App\Enums\HabitOccurrenceState;
use App\Models\Habit;
use App\Models\HabitOccurrence;
use App\Models\Season;
use App\Services\Habits\HabitRewardCalculator;
use App\Services\Progression\PersistProgressionSnapshots;
use App\Services\Progression\ReconcileSeasonProgression;
use Illuminate\Support\Facades\DB;

class RecalculateHabitProgression
{
    public function __construct(
        private readonly HabitRewardCalculator $rewardCalculator,
        private readonly PersistProgressionSnapshots $persistSnapshots,
        private readonly ReconcileSeasonProgression $reconcileSeason,
    ) {}

    public function execute(Habit $habit, Season $fromSeason, bool $forceFullReplay = false): Habit
    {
        return DB::transaction(function () use ($habit, $fromSeason, $forceFullReplay): Habit {
            $lockedHabit = Habit::withTrashed()->lockForUpdate()->findOrFail($habit->id);
            $seasons = Season::query()
                ->where('user_id', $lockedHabit->user_id)
                ->where('season_number', '>=', $fromSeason->season_number)
                ->orderBy('season_number')
                ->lockForUpdate()
                ->get();

            // A historical correction changes the baseline for every later Season of this Habit.

            foreach ($seasons as $season) {
                [$streak, $boundaryIsStable] = $this->replaySeason($lockedHabit, $season);
                if (! $forceFullReplay && $boundaryIsStable) {
                    break;
                }
            }
            // A reset can end propagation before the latest Season; preserve its already-valid current streak.

            if (($forceFullReplay || $season->is($seasons->last())) && $lockedHabit->current_streak !== $streak) {
                $lockedHabit->update(['current_streak' => $streak]);
            }

            return $lockedHabit->refresh();
        }, 3);
    }

    private function replaySeason(Habit $lockedHabit, Season $lockedSeason): array
    {
        $baselineOccurrence = HabitOccurrence::query()
            ->where('habit_id', $lockedHabit->id)
            ->where('occurrence_date', '<', $lockedSeason->start_date->toDateString())
            ->latest('occurrence_date')
            ->lockForUpdate()
            ->first();
        $streak = $baselineOccurrence?->streak_after ?? 0;
        $occurrences = HabitOccurrence::query()
            ->where('habit_id', $lockedHabit->id)
            ->where('season_id', $lockedSeason->id)
            ->orderBy('occurrence_date')
            ->lockForUpdate()
            ->get();
        $oldBoundary = $occurrences->last()?->streak_after;

        foreach ($occurrences as $occurrence) {
            [$streak, $multiplier, $earnedSp] = $this->progressOccurrence($occurrence, $streak);

            $occurrence->fill([
                'streak_after' => $streak,
                'reward_multiplier' => $multiplier,
                'earned_sp' => $earnedSp,
            ]);
        }

        $this->persistSnapshots->execute($occurrences->filter(fn ($occurrence) => $occurrence->isDirty()));
        $this->reconcileSeason->execute($lockedSeason);

        // An empty Season has no saved boundary to prove that propagation can stop.
        return [$streak, $oldBoundary !== null && $oldBoundary === $streak];
    }

    /** @return array{int, float, int} */
    private function progressOccurrence(HabitOccurrence $occurrence, int $streak): array
    {
        return match ($occurrence->state) {
            HabitOccurrenceState::Completed => $this->completedProgress($occurrence, $streak + 1),
            HabitOccurrenceState::Missed => [0, 0.0, 0],
            HabitOccurrenceState::Skipped,
            HabitOccurrenceState::Pending,
            null => [$streak, 0.0, 0],
        };
    }

    /** @return array{int, float, int} */
    private function completedProgress(HabitOccurrence $occurrence, int $streak): array
    {
        $reward = $this->rewardCalculator->calculate($occurrence->base_reward, $streak);

        return [$streak, $reward['multiplier'], $reward['points']];
    }
}
