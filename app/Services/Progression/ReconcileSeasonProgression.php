<?php

// Rebuilds Season totals from their owned reward records and refreshes finalized Rank.
// Depends on the five progression ledgers and the shared rank calculator; callers keep source edits in the same transaction.

namespace App\Services\Progression;

use App\Models\Season;
use App\Services\Seasons\SeasonRankCalculator;
use Illuminate\Support\Facades\DB;

class ReconcileSeasonProgression
{
    public function __construct(private readonly SeasonRankCalculator $ranks) {}

    public function execute(Season $season): Season
    {
        return DB::transaction(function () use ($season): Season {
            $lockedSeason = Season::query()->lockForUpdate()->findOrFail($season->id);
            $points = (int) ($lockedSeason->rewardedTasks()->where('user_id', $lockedSeason->user_id)->sum('earned_sp')
                + $lockedSeason->habitOccurrences()->where('user_id', $lockedSeason->user_id)->sum('earned_sp')
                + $lockedSeason->diaryEntries()->where('user_id', $lockedSeason->user_id)->sum('earned_sp')
                + $lockedSeason->objectives()->where('user_id', $lockedSeason->user_id)->sum('earned_sp')
                + $lockedSeason->violations()->where('user_id', $lockedSeason->user_id)->sum('penalty_sp'));
            $lockedSeason->season_points = $points;
            if ($lockedSeason->finalized_at !== null) {
                $lockedSeason->rank = $this->ranks->calculate($points)->key;
            }
            if ($lockedSeason->isDirty()) {
                $lockedSeason->save();
            }

            return $lockedSeason;
        }, 3);
    }
}
