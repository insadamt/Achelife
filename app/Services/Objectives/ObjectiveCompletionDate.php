<?php

// Resolves activity dates without moving the actual edit timestamp; legacy dates are bounded to the original Season.
// Depends on the saved profile timezone and persisted Season calendar boundaries.

namespace App\Services\Objectives;

use App\Models\Objective;
use App\Models\Season;
use App\Services\Calendar\UserCalendar;
use Carbon\CarbonImmutable;

class ObjectiveCompletionDate
{
    public function __construct(private readonly UserCalendar $calendar) {}

    public function forObjective(Objective $objective, Season $season): CarbonImmutable
    {
        $date = $objective->completed_on ?? $this->calendar->dateOf($season->user, $objective->completed_at);

        return $this->boundToSeason($date, $season);
    }

    public function boundToSeason(CarbonImmutable $date, Season $season): CarbonImmutable
    {
        return $date->max($season->start_date)->min($season->end_date);
    }
}
