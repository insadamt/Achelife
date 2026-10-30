<?php

// Seeds unrelated contributions with genuine, internally valid source records rather than unsupported Season balances.
// Depends on Task completion snapshots, Law penalty rules, and the common Season reconciler.

namespace Tests\Concerns;

use App\Enums\LawSeverity;
use App\Models\Season;
use App\Models\User;
use App\Services\Progression\ReconcileSeasonProgression;

trait SeedsProgressionContributions
{
    protected function seedProgressionContribution(User $user, Season $season, int $points): void
    {
        if ($points < 0) {
            for ($remaining = -$points; $remaining > 0; $remaining -= 10) {
                $law = $user->laws()->create(['name' => 'Unrelated penalty '.$remaining, 'severity' => LawSeverity::Minor, 'created_on' => $season->start_date]);
                $law->violations()->create(['user_id' => $user->id, 'season_id' => $season->id, 'violation_date' => $season->start_date, 'severity_snapshot' => LawSeverity::Minor, 'base_penalty_snapshot' => -10, 'sequence_number' => 1, 'penalty_sp' => -10]);
            }
        } else {
            foreach ([16, 8, 4, 2] as $reward) {
                while ($points >= $reward) {
                    $early = in_array($reward, [16, 2], true);
                    $user->tasks()->create([
                        'title' => 'Unrelated source reward', 'scheduled_date' => $early ? $season->start_date->addDay() : $season->start_date,
                        'important' => $reward >= 8, 'completed_at' => $season->start_date->setTime(12, 0),
                        'completion_timing' => $early ? 'early' : 'on_time', 'importance_at_completion' => $reward >= 8,
                        'earned_sp' => $reward, 'reward_season_id' => $season->id,
                    ]);
                    $points -= $reward;
                }
            }
            $this->assertSame(0, $points, 'Fixture contribution must be representable by valid Task rewards.');
        }
        app(ReconcileSeasonProgression::class)->execute($season);
    }
}
