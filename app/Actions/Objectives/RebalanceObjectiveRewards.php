<?php

// Replays module rewards and reconciles the Season from all source records; depends on shared calculators and transactional accounting.

namespace App\Actions\Objectives;

use App\Models\Objective;
use App\Models\Season;
use App\Services\Objectives\ObjectiveRewardCalculator;
use App\Services\Progression\ReconcileSeasonProgression;
use Illuminate\Database\Eloquent\Collection;

class RebalanceObjectiveRewards
{
    public function __construct(private readonly ObjectiveRewardCalculator $rewardCalculator, private readonly ReconcileSeasonProgression $reconcileSeason) {}

    /** @param Collection<int, Objective> $objectives */
    public function execute(Season $season, Collection $objectives, int $previousContribution): void
    {
        $rewardPerObjective = $this->rewardCalculator->rewardPerObjective($objectives->count());
        $rebalancedContribution = 0;

        foreach ($objectives as $objective) {
            $earnedSp = $objective->completed_at === null ? null : $rewardPerObjective;
            $objective->fill(['earned_sp' => $earnedSp]);

            if ($objective->isDirty()) {
                $objective->save();
            }

            $rebalancedContribution += $earnedSp ?? 0;
        }

        $this->reconcileSeason->execute($season);
    }
}
