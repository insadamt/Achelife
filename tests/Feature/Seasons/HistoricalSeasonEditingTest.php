<?php

// Guards historical corrections and archive compatibility using existing payloads, reward snapshots, and persisted Season boundaries.

namespace Tests\Feature\Seasons;

use App\Actions\Habits\RecalculateHabitProgression;
use App\Actions\Habits\UpdateHabitOccurrence;
use App\Actions\Objectives\CreateObjective;
use App\Actions\Objectives\ToggleObjectiveCompletion;
use App\Actions\Portability\RestoreAccountArchive;
use App\Actions\Seasons\ResolveUserSeasonCycle;
use App\Actions\Seasons\StartNextSeason;
use App\Data\Portability\AccountRestoreRequest;
use App\Models\User;
use App\Services\Portability\AccountArchiveExporter;
use App\Services\Portability\AccountArchiveValidator;
use App\Services\Seasons\ResolveEditableSeason;
use App\Services\Seasons\SeasonRankCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesDiaryEntries;
use Tests\Concerns\CreatesHabits;
use Tests\Concerns\SeedsProgressionContributions;
use Tests\TestCase;

class HistoricalSeasonEditingTest extends TestCase
{
    use CreatesDiaryEntries, CreatesHabits, RefreshDatabase;
    use SeedsProgressionContributions;

    public function test_habit_correction_replays_later_season_rewards_and_is_idempotent(): void
    {
        $user = $this->userCreatedOn('2026-01-01');
        $habit = $this->createHabit($user, '2026-01-22');
        $updates = app(UpdateHabitOccurrence::class);
        for ($day = 22; $day <= 29; $day++) {
            $date = CarbonImmutable::parse("2026-01-{$day}");
            $updates->toggleBoolean($user, $habit, $date, $date);
        }
        $updates->toggleBoolean($user, $habit, CarbonImmutable::parse('2026-01-31'), CarbonImmutable::parse('2026-01-31'));
        $firstSeason = $user->seasons()->where('season_number', 1)->sole();
        $secondSeason = $user->seasons()->where('season_number', 2)->sole();
        $this->seedProgressionContribution($user, $firstSeason, 16);
        $this->seedProgressionContribution($user, $secondSeason, 24);

        $updates->toggleBoolean($user, $habit, CarbonImmutable::parse('2026-01-30'), CarbonImmutable::parse('2026-01-31'));

        $this->assertSame(52, $firstSeason->refresh()->season_points);
        $this->assertSame(30, $secondSeason->refresh()->season_points);
        $this->assertSame(10, $habit->refresh()->current_streak);
        $this->assertSame(6, $habit->occurrences()->whereDate('occurrence_date', '2026-01-31')->sole()->earned_sp);
        app(RecalculateHabitProgression::class)->execute($habit, $firstSeason);
        $this->assertSame(52, $firstSeason->refresh()->season_points);
        $this->assertSame(30, $secondSeason->refresh()->season_points);

        $updates->clear($user, $habit, CarbonImmutable::parse('2026-01-30'), CarbonImmutable::parse('2026-01-31'));
        $this->assertSame(48, $firstSeason->refresh()->season_points);
        $this->assertSame(28, $secondSeason->refresh()->season_points);
        $this->assertSame(1, $habit->refresh()->current_streak);
    }

    public function test_habit_correction_replays_rewards_across_a_season_without_occurrences(): void
    {
        $user = $this->userCreatedOn('2026-01-01');
        $habit = $this->createHabit($user, '2026-01-22');
        $updates = app(UpdateHabitOccurrence::class);
        foreach (range(22, 30) as $day) {
            $date = CarbonImmutable::parse("2026-01-{$day}");
            $updates->toggleBoolean($user, $habit, $date, $date);
        }

        $seasonTwoStart = CarbonImmutable::parse('2026-01-31');
        $seasonThreeStart = CarbonImmutable::parse('2026-03-02');
        $updates->toggleBoolean($user, $habit, $seasonTwoStart, $seasonTwoStart);
        $updates->toggleBoolean($user, $habit, $seasonThreeStart, $seasonThreeStart);
        [$first, $second, $third] = $user->seasons()->orderBy('season_number')->get()->all();

        // Reproduce stored history with no Habit occurrences in the intervening Season.
        $habit->occurrences()->where('season_id', $second->id)->delete();
        app(RecalculateHabitProgression::class)->execute($habit, $first, forceFullReplay: true);
        $this->assertSame(6, $third->refresh()->season_points);

        $lastDayOfFirstSeason = CarbonImmutable::parse('2026-01-30');
        $updates->clear($user, $habit, $lastDayOfFirstSeason, $seasonThreeStart);
        $this->assertSame(32, $first->refresh()->season_points);
        $this->assertSame(0, $second->refresh()->season_points);
        $this->assertSame(4, $third->refresh()->season_points);
        $this->assertSame(1, $habit->refresh()->current_streak);

        $updates->toggleBoolean($user, $habit, $lastDayOfFirstSeason, $seasonThreeStart);
        $this->assertSame(36, $first->refresh()->season_points);
        $this->assertSame(6, $third->refresh()->season_points);
        $this->assertSame(10, $habit->refresh()->current_streak);
        $this->assertFalse($habit->occurrences()->where('season_id', $second->id)->exists());
    }

    public function test_diary_correction_updates_later_streaks_and_preserves_stale_revision_guard(): void
    {
        $user = $this->diaryUserCreatedOn('2026-01-01');
        for ($day = 22; $day <= 29; $day++) {
            $this->autosaveDiary($user, "2026-01-{$day}");
        }
        $laterEntry = $this->autosaveDiary($user, '2026-01-31');
        $firstSeason = $user->seasons()->where('season_number', 1)->sole();
        $secondSeason = $laterEntry->season;
        $finalizedAt = $firstSeason->finalized_at;

        $this->autosaveDiary($user, '2026-01-30', today: '2026-01-31');
        $this->assertSame(36, $firstSeason->refresh()->season_points);
        $this->assertSame(6, $secondSeason->refresh()->season_points);
        $this->assertSame(10, $laterEntry->refresh()->streak_after);
        $this->assertTrue($finalizedAt->equalTo($firstSeason->finalized_at));

        $this->autosaveDiary($user, '2026-01-30', text: 'short', revision: 1, today: '2026-01-31');
        $this->assertSame(6, $laterEntry->refresh()->earned_sp);
        $this->autosaveDiary($user, '2026-01-30', text: 'short', revision: 2, today: '2026-01-31');
        $this->assertSame(32, $firstSeason->refresh()->season_points);
        $this->assertSame(4, $secondSeason->refresh()->season_points);
        $this->assertSame(1, $laterEntry->refresh()->streak_after);
    }

    public function test_historical_diary_edits_work_during_intermission_and_gaps_remain_unavailable(): void
    {
        $user = $this->diaryUserCreatedOn('2026-01-01');
        $user->update(['season_rollover_preference' => 'manual']);
        $this->autosaveDiary($user, '2026-01-30');
        $this->autosaveDiary($user, '2026-01-30', text: 'short', revision: 2, today: '2026-02-10');
        $this->assertSame(0, $user->seasons()->sole()->season_points);
        app(StartNextSeason::class)->execute($user, CarbonImmutable::parse('2026-02-10'));
        $laterEntry = $this->autosaveDiary($user, '2026-02-10');
        $this->autosaveDiary($user, '2026-01-30', revision: 3, today: '2026-02-10');
        $this->assertSame(2, $laterEntry->refresh()->streak_after);

        foreach (['2026-02-05', '2026-02-11', '2025-12-31'] as $invalidDate) {
            try {
                app(ResolveEditableSeason::class)->execute($user, CarbonImmutable::parse($invalidDate), CarbonImmutable::parse('2026-02-10'), 'date');
                $this->fail('Gap, future, and pre-account dates must stay unavailable.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('date', $exception->errors());
            }
        }
    }

    public function test_historical_calendars_are_reachable_and_owner_scoped(): void
    {
        CarbonImmutable::setTestNow('2026-01-31 12:00:00');
        $user = $this->userCreatedOn('2026-01-01');
        $this->createHabit($user, '2026-01-22');
        app(ResolveUserSeasonCycle::class)->execute($user);
        $user->seasons()->update(['introduced_at' => now(), 'recap_seen_at' => now()]);
        $firstSeason = $user->seasons()->where('season_number', 1)->sole();

        $this->actingAs($user)->get('/habits?season='.$firstSeason->id)->assertInertia(fn (Assert $page) => $page
            ->where('currentSeason.id', $firstSeason->id)
            ->has('seasons', 2)
            ->where('habits.0.days.21.clickable', true));
        $this->get('/constitution?season='.$firstSeason->id)->assertInertia(fn (Assert $page) => $page
            ->where('currentSeason.id', $firstSeason->id));
        $this->get('/diary?date=2026-01-22')->assertInertia(fn (Assert $page) => $page
            ->where('selectedDay.editable', true));

        $otherUser = $this->userCreatedOn('2026-01-01');
        $otherSeason = app(ResolveUserSeasonCycle::class)->execute($otherUser)->latestSeason;
        $this->get('/habits?season='.$otherSeason->id)->assertNotFound();
        $this->get('/constitution?season='.$otherSeason->id)->assertNotFound();
    }

    public function test_historical_objective_edits_refresh_rank_and_round_trip_with_existing_archive_format(): void
    {
        CarbonImmutable::setTestNow('2026-01-01 12:00:00');
        $source = $this->userCreatedOn('2026-01-01');
        $season = app(ResolveUserSeasonCycle::class)->execute($source)->latestSeason;
        $objective = app(CreateObjective::class)->execute($source, $season, 'Original outcome');
        CarbonImmutable::setTestNow('2026-01-31 12:00:00');
        app(ResolveUserSeasonCycle::class)->execute($source);
        app(ToggleObjectiveCompletion::class)->execute($objective);
        app(CreateObjective::class)->execute($source, $season, 'Added historical outcome');
        $this->assertSame(150, $season->refresh()->season_points);
        $this->assertSame(app(SeasonRankCalculator::class)->calculate(150)->key, $season->rank);
        $target = User::factory()->create(['onboarding_step' => 'path', 'onboarding_completed_at' => null]);
        $path = app(AccountArchiveExporter::class)->export($source);

        try {
            $archive = app(AccountArchiveValidator::class)->validate($path);
            $this->assertSame(AccountArchiveExporter::FORMAT_VERSION, $archive->manifest['archive_format_version']);
            app(RestoreAccountArchive::class)->execute($target, $archive, new AccountRestoreRequest(freshInstall: true));
            $restoredSeason = $target->seasons()->where('season_number', 1)->sole();
            $this->assertSame(150, $restoredSeason->season_points);
            $this->assertSame($season->rank, $restoredSeason->rank);
            $this->assertSame(2, $restoredSeason->objectives()->count());
        } finally {
            @unlink($path);
        }
    }
}
