<?php

// Sums daily progression using stored activity dates and legacy Objective adapters; depends on the five source ledgers.

namespace App\Services\Seasons;

use App\Models\Season;
use App\Models\User;
use App\Services\Objectives\ObjectiveCompletionDate;
use Carbon\CarbonImmutable;

class SeasonPointsAttributedOnDate
{
    public function __construct(private readonly ObjectiveCompletionDate $objectiveDates) {}

    public function calculate(User $user, Season $season, CarbonImmutable $date): int
    {
        $taskPoints = $user->tasks()
            ->where('reward_season_id', $season->id)
            ->whereDate('completed_at', $date)
            ->sum('earned_sp');
        $habitPoints = $user->habitOccurrences()
            ->where('season_id', $season->id)
            ->whereDate('occurrence_date', $date)
            ->sum('earned_sp');
        $diaryPoints = $user->diaryEntries()
            ->where('season_id', $season->id)
            ->whereDate('entry_date', $date)
            ->sum('earned_sp');
        $objectivePoints = $season->objectives()->whereNotNull('completed_at')->get()
            ->filter(fn ($objective) => $this->objectiveDates->forObjective($objective, $season)->isSameDay($date))
            ->sum('earned_sp');
        $violationPoints = $user->violations()
            ->where('season_id', $season->id)
            ->whereDate('violation_date', $date)
            ->sum('penalty_sp');

        return (int) ($taskPoints + $habitPoints + $diaryPoints + $objectivePoints + $violationPoints);
    }
}
