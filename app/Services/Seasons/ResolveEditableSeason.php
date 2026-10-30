<?php

// Resolves dated corrections to their original Season so historical rewards stay attributed correctly.
// Depends on the persisted Season cycle; future dates and intermission gaps remain unavailable.

namespace App\Services\Seasons;

use App\Actions\Seasons\ResolveUserSeasonCycle;
use App\Models\Season;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class ResolveEditableSeason
{
    public function __construct(private readonly ResolveUserSeasonCycle $resolveSeasonCycle) {}

    public function execute(User $user, CarbonImmutable $date, CarbonImmutable $today, string $errorField): Season
    {
        $this->resolveSeasonCycle->execute($user, $today);

        if ($date->isAfter($today) || $date->isBefore($user->calendar_started_on)) {
            throw ValidationException::withMessages([$errorField => 'This date is unavailable.']);
        }

        $season = $user->seasons()
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->first();

        if ($season === null) {
            throw ValidationException::withMessages([$errorField => 'This date falls outside a Season.']);
        }

        return $season;
    }
}
