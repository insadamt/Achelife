<?php

// Replays Diary days across affected and later Seasons; depends on persisted date boundaries and reward rules to preserve gap handling and exact SP deltas.

namespace App\Actions\Diary;

use App\Models\DiaryEntry;
use App\Models\Season;
use App\Models\User;
use App\Services\Diary\DiaryRewardCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class RecalculateDiaryProgression
{
    public function __construct(private readonly DiaryRewardCalculator $rewardCalculator) {}

    public function execute(User $user, Season $fromSeason, CarbonImmutable $today): void
    {
        DB::transaction(function () use ($user, $fromSeason, $today): void {
            $seasons = $user->seasons()
                ->where('season_number', '>=', $fromSeason->season_number)
                ->whereDate('start_date', '<=', $today)
                ->orderBy('season_number')
                ->lockForUpdate()
                ->get();

            // Later streak multipliers depend on the corrected Season's final writing day.

            foreach ($seasons as $season) {
                $this->replaySeason($user, $season, $today);
            }
        }, 3);
    }

    private function replaySeason(User $user, Season $lockedSeason, CarbonImmutable $today): void
    {
        $entries = DiaryEntry::query()
            ->where('user_id', $user->id)
            ->where('season_id', $lockedSeason->id)
            ->orderBy('entry_date')
            ->lockForUpdate()
            ->get()
            ->keyBy(fn (DiaryEntry $entry): string => $entry->entry_date->toDateString());
        $previousReward = $entries->sum('earned_sp');
        $streak = $this->baselineStreak($user, $lockedSeason);
        $recalculatedReward = 0;
        $replayThrough = $today->min($lockedSeason->end_date);

        for ($date = $lockedSeason->start_date; $date->lessThanOrEqualTo($replayThrough); $date = $date->addDay()) {
            $entry = $entries->get($date->toDateString());

            if ($entry?->is_completed) {
                $streak++;
                $reward = $this->rewardCalculator->calculate($streak);
                $entry->fill([
                    'streak_after' => $streak,
                    'reward_multiplier' => $reward['multiplier'],
                    'earned_sp' => $reward['points'],
                ]);
                $recalculatedReward += $reward['points'];
            } elseif ($date->isBefore($today)) {
                $streak = 0;
                $entry?->fill(['streak_after' => 0, 'reward_multiplier' => 0, 'earned_sp' => 0]);
            } else {
                $entry?->fill(['streak_after' => $streak, 'reward_multiplier' => 0, 'earned_sp' => 0]);
            }

            if ($entry?->isDirty()) {
                $entry->save();
            }
        }

        $delta = $recalculatedReward - $previousReward;
        $newSeasonPoints = $lockedSeason->season_points + $delta;

        if ($delta !== 0) {
            $lockedSeason->update(['season_points' => $newSeasonPoints]);
        }
    }

    private function baselineStreak(User $user, Season $season): int
    {
        $previousSeasonEnd = $user->seasons()
            ->where('season_number', '<', $season->season_number)
            ->latest('season_number')
            ->value('end_date');

        if ($previousSeasonEnd === null) {
            return 0;
        }

        $entry = $user->diaryEntries()->whereDate('entry_date', $previousSeasonEnd)->lockForUpdate()->first();

        return $entry?->is_completed ? $entry->streak_after : 0;
    }
}
