<?php

// Deletes violations and reconciles their original Season penalties; depends on ownership checks, Season synchronization, and penalty replay.

namespace App\Actions\Constitution;

use App\Actions\Seasons\ResolveUserSeasonCycle;
use App\Models\Law;
use App\Models\Season;
use App\Models\User;
use App\Models\Violation;
use App\Services\Calendar\UserCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

class DeleteViolation
{
    public function __construct(
        private readonly ResolveUserSeasonCycle $resolveSeasonCycle,
        private readonly RecalculateLawViolations $recalculateViolations,
        private readonly UserCalendar $userCalendar,
    ) {}

    public function execute(User $user, Violation $violation, ?CarbonImmutable $today = null): void
    {
        if ($violation->user_id !== $user->id) {
            throw new AuthorizationException;
        }

        $calendarToday = ($today ?? $this->userCalendar->today($user))->startOfDay();

        DB::transaction(function () use ($user, $violation, $calendarToday): void {
            $this->resolveSeasonCycle->execute($user, $calendarToday);
            $lockedViolation = Violation::query()->lockForUpdate()->findOrFail($violation->id);

            $season = Season::query()->findOrFail($lockedViolation->season_id);

            $lockedLaw = Law::query()->lockForUpdate()->findOrFail($lockedViolation->law_id);
            $previousPenaltyTotal = $lockedLaw->violations()
                ->where('season_id', $season->id)
                ->lockForUpdate()
                ->get()
                ->sum('penalty_sp');
            $lockedViolation->delete();
            $this->recalculateViolations->execute($lockedLaw, $season, $previousPenaltyTotal);
        }, 3);
    }
}
