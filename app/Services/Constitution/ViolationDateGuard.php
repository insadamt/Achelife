<?php

// Validates violation ownership, lifecycle, and calendar bounds; uses dated Seasons to allow historical corrections without gap entries.

namespace App\Services\Constitution;

use App\Models\Law;
use App\Models\Season;
use App\Models\User;
use App\Services\Seasons\ResolveEditableSeason;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

class ViolationDateGuard
{
    public function __construct(private readonly ResolveEditableSeason $resolveEditableSeason) {}

    public function forNewViolation(User $user, Law $law, CarbonImmutable $date, CarbonImmutable $today): Season
    {
        if ($law->user_id !== $user->id) {
            throw new AuthorizationException;
        }

        if ($law->archived_at !== null) {
            throw ValidationException::withMessages(['law' => 'Archived Laws cannot receive new violations.']);
        }

        return $this->validateDate($user, $law, $date, $today);
    }

    public function forCorrection(User $user, Law $law, CarbonImmutable $date, CarbonImmutable $today): Season
    {
        if ($law->user_id !== $user->id) {
            throw new AuthorizationException;
        }

        return $this->validateDate($user, $law, $date, $today);
    }

    private function validateDate(User $user, Law $law, CarbonImmutable $date, CarbonImmutable $today): Season
    {
        $season = $this->resolveEditableSeason->execute($user, $date, $today, 'date');

        if ($date->isAfter($today)) {
            throw ValidationException::withMessages(['date' => 'A violation cannot be recorded in the future.']);
        }

        if ($date->isBefore($law->created_on)) {
            throw ValidationException::withMessages(['date' => 'A violation cannot predate the Law.']);
        }

        return $season;
    }
}
