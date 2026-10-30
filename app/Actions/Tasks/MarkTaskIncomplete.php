<?php

// Reopens completed Tasks and reverses their exact original reward; depends on the Season cycle and stored completion snapshots.

namespace App\Actions\Tasks;

use App\Actions\Seasons\ResolveUserSeasonCycle;
use App\Models\Season;
use App\Models\Task;
use App\Models\User;
use App\Services\Calendar\UserCalendar;
use App\Services\Progression\ReconcileSeasonProgression;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MarkTaskIncomplete
{
    public function __construct(
        private readonly ResolveUserSeasonCycle $resolveSeasonCycle,
        private readonly UserCalendar $userCalendar,
        private readonly ReconcileSeasonProgression $reconcileSeason,
    ) {}

    public function execute(User $user, Task $task, ?CarbonImmutable $today = null): Task
    {
        if ($task->user_id !== $user->id) {
            throw new AuthorizationException;
        }

        $calendarDate = ($today ?? $this->userCalendar->today($user))->startOfDay();

        return DB::transaction(function () use ($user, $task, $calendarDate): Task {
            $this->resolveSeasonCycle->execute($user, $calendarDate);
            $lockedTask = Task::query()->lockForUpdate()->findOrFail($task->id);

            if ($lockedTask->completed_at === null || $lockedTask->reward_season_id === null || $lockedTask->earned_sp === null) {
                throw ValidationException::withMessages(['task' => 'This Task is not completed.']);
            }

            $rewardSeason = Season::query()->lockForUpdate()->findOrFail($lockedTask->reward_season_id);
            $lockedTask->update([
                'completed_at' => null,
                'completion_timing' => null,
                'importance_at_completion' => null,
                'earned_sp' => null,
                'reward_season_id' => null,
            ]);

            $this->reconcileSeason->execute($rewardSeason);

            return $lockedTask->refresh();
        });
    }
}
