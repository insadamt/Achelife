<?php

// Replays Diary snapshots until a stable Season boundary; depends on persisted dates, batched writes, and complete source-total reconciliation.

namespace App\Actions\Diary;

use App\Models\DiaryEntry;
use App\Models\Season;
use App\Models\User;
use App\Services\Diary\DiaryRewardCalculator;
use App\Services\Progression\PersistProgressionSnapshots;
use App\Services\Progression\ReconcileSeasonProgression;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class RecalculateDiaryProgression
{
    public function __construct(
        private readonly DiaryRewardCalculator $rewardCalculator,
        private readonly PersistProgressionSnapshots $persistSnapshots,
        private readonly ReconcileSeasonProgression $reconcileSeason,
    ) {}

    public function execute(User $user, Season $fromSeason, CarbonImmutable $today, bool $forceFullReplay = false): void
    {
        DB::transaction(function () use ($user, $fromSeason, $today, $forceFullReplay): void {
            $seasons = $user->seasons()
                ->where('season_number', '>=', $fromSeason->season_number)
                ->whereDate('start_date', '<=', $today)
                ->orderBy('season_number')
                ->lockForUpdate()
                ->get();

            // Later streak multipliers depend on the corrected Season's final writing day.

            foreach ($seasons as $season) {
                $boundaryChanged = $this->replaySeason($user, $season, $today);
                if (! $forceFullReplay && ! $boundaryChanged) {
                    break;
                }
            }
        }, 3);
    }

    private function replaySeason(User $user, Season $lockedSeason, CarbonImmutable $today): bool
    {
        $entries = DiaryEntry::query()
            ->where('user_id', $user->id)
            ->where('season_id', $lockedSeason->id)
            ->orderBy('entry_date')
            ->lockForUpdate()
            ->get()
            ->keyBy(fn (DiaryEntry $entry): string => $entry->entry_date->toDateString());
        $oldBoundary = $entries->get($lockedSeason->end_date->toDateString())?->streak_after ?? 0;
        $streak = $this->baselineStreak($user, $lockedSeason);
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
            } elseif ($date->isBefore($today)) {
                $streak = 0;
                $entry?->fill(['streak_after' => 0, 'reward_multiplier' => 0, 'earned_sp' => 0]);
            } else {
                $entry?->fill(['streak_after' => $streak, 'reward_multiplier' => 0, 'earned_sp' => 0]);
            }

        }

        $this->persistSnapshots->execute($entries->filter(fn ($entry) => $entry->isDirty()));
        $this->reconcileSeason->execute($lockedSeason);
        $newBoundary = $entries->get($lockedSeason->end_date->toDateString())?->streak_after ?? 0;

        return $oldBoundary !== $newBoundary;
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

        $entry = $user->diaryEntries()->where('entry_date', '>=', substr((string) $previousSeasonEnd, 0, 10))
            ->where('entry_date', '<', CarbonImmutable::parse($previousSeasonEnd)->addDay()->toDateString())->lockForUpdate()->first();

        return $entry?->is_completed ? $entry->streak_after : 0;
    }
}
