<?php

// Rebuilds derived progression from preserved account inputs for explicit repair and legacy restore.
// Depends on original rule snapshots and module replay actions; all writes remain in the caller's transaction.

namespace App\Services\Progression;

use App\Actions\Constitution\RecalculateLawViolations;
use App\Actions\Diary\RecalculateDiaryProgression;
use App\Actions\Habits\RecalculateHabitProgression;
use App\Actions\Objectives\RebalanceObjectiveRewards;
use App\Enums\HabitOccurrenceKind;
use App\Enums\HabitOccurrenceState;
use App\Enums\HabitType;
use App\Enums\TaskCompletionTiming;
use App\Models\Habit;
use App\Models\User;
use App\Services\Calendar\UserCalendar;
use App\Services\Diary\DiaryContentNormalizer;
use App\Services\Habits\NormalizeHabitNumericValue;
use App\Services\Objectives\ObjectiveCompletionDate;
use App\Services\Tasks\TaskRewardCalculator;
use Illuminate\Support\Facades\DB;

class RebuildAccountProgression
{
    public function __construct(
        private readonly RecalculateHabitProgression $habits,
        private readonly RecalculateDiaryProgression $diary,
        private readonly RebalanceObjectiveRewards $objectives,
        private readonly RecalculateLawViolations $violations,
        private readonly ReconcileSeasonProgression $seasons,
        private readonly NormalizeHabitNumericValue $numericValues,
        private readonly DiaryContentNormalizer $diaryContent,
        private readonly ObjectiveCompletionDate $objectiveDates,
        private readonly UserCalendar $calendar,
        private readonly TaskRewardCalculator $taskRewards,
    ) {}

    public function execute(User $user): void
    {
        DB::transaction(function () use ($user): void {
            User::query()->lockForUpdate()->findOrFail($user->id);
            $seasons = $user->seasons()->orderBy('season_number')->get();
            if ($seasons->isEmpty()) {
                return;
            }
            $today = $this->calendar->today($user);
            foreach (Habit::withTrashed()->where('user_id', $user->id)->get() as $habit) {
                foreach ($habit->occurrences()->get() as $occurrence) {
                    $occurrence->base_reward = $occurrence->difficulty_snapshot->baseReward();
                    if ($habit->type === HabitType::Numeric && $occurrence->numeric_value !== null && $occurrence->state !== HabitOccurrenceState::Skipped) {
                        $occurrence->numeric_value = $this->numericValues->execute($occurrence->numeric_value);
                        $complete = $this->numericValues->reachesTarget($occurrence->numeric_value, $occurrence->target_snapshot);
                        $occurrence->state = $complete ? HabitOccurrenceState::Completed : ($occurrence->occurrence_kind === HabitOccurrenceKind::FlexibleExtra ? null : ($occurrence->occurrence_date->isBefore($today) ? HabitOccurrenceState::Missed : HabitOccurrenceState::Pending));
                    } elseif ($occurrence->state === HabitOccurrenceState::Pending && $occurrence->occurrence_date->isBefore($today)) {
                        $occurrence->state = HabitOccurrenceState::Missed;
                    }
                    if ($occurrence->isDirty()) {
                        $occurrence->save();
                    }
                }
                $this->habits->execute($habit, $seasons->first(), forceFullReplay: true);
            }
            foreach ($user->diaryEntries()->get() as $entry) {
                $normalized = $this->diaryContent->normalize($user, $entry->content);
                $entry->fill([
                    'plain_text' => $normalized->plainText, 'valid_character_count' => $normalized->characterCount,
                    'is_completed' => $normalized->characterCount >= 20 && $entry->language_code !== null && $entry->mood !== null && $entry->mood_group !== null,
                ]);
                if ($entry->isDirty()) {
                    $entry->save();
                }
                $existingMentions = $entry->mentions()->orderBy('node_index')->get(['person_id', 'node_index', 'display_text'])->toArray();
                if ($existingMentions !== $normalized->mentions) {
                    $entry->mentions()->delete();
                    $entry->mentions()->createMany($normalized->mentions);
                }
            }
            $this->diary->execute($user, $seasons->first(), $today, forceFullReplay: true);
            foreach ($user->tasks()->whereNotNull('reward_season_id')->get() as $task) {
                if ($task->completed_at === null) {
                    $task->update(['completion_timing' => null, 'importance_at_completion' => null, 'earned_sp' => null, 'reward_season_id' => null]);

                    continue;
                }
                $important = $task->importance_at_completion ?? $task->important;
                $timing = $task->completion_timing ?? $this->taskRewards->calculate($important, $task->scheduled_date, $this->calendar->dateOf($user, $task->completed_at))->timing;
                $task->importance_at_completion = $important;
                $task->completion_timing = $timing;
                $base = $timing === TaskCompletionTiming::Early ? ($important ? 16 : 2) : ($important ? 8 : 4);
                $task->earned_sp = $timing === TaskCompletionTiming::Late ? intdiv($base, 2) : $base;
                if ($task->isDirty()) {
                    $task->save();
                }
            }
            foreach ($seasons as $season) {
                $objectives = $season->objectives()->get();
                foreach ($objectives as $objective) {
                    $objective->completed_on = $objective->completed_at === null ? null : $this->objectiveDates->forObjective($objective, $season);
                    if ($objective->isDirty()) {
                        $objective->save();
                    }
                }
                $this->objectives->execute($season, $objectives, (int) $objectives->sum('earned_sp'));
                foreach ($user->laws()->whereHas('violations', fn ($query) => $query->where('season_id', $season->id))->get() as $law) {
                    foreach ($law->violations()->where('season_id', $season->id)->get() as $violation) {
                        $base = $violation->severity_snapshot->basePenalty();
                        $violation->fill(['base_penalty_snapshot' => $base, 'penalty_sp' => $base * $violation->sequence_number]);
                        if ($violation->isDirty()) {
                            $violation->save();
                        }
                    }
                    $this->violations->execute($law, $season, 0);
                }
                $this->seasons->execute($season);
            }
        }, 3);
    }
}
