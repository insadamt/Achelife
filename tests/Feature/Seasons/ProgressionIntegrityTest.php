<?php

// Reproduces the audited integrity failures and verifies atomic correction, conflict handling, and explicit repair.
// Depends on real module actions and isolated database fixtures, including older stored shapes.

namespace Tests\Feature\Seasons;

use App\Actions\Diary\AutosaveDiaryEntry;
use App\Actions\Habits\SynchronizeHabitOccurrences;
use App\Actions\Habits\UpdateHabitOccurrence;
use App\Actions\Objectives\CreateObjective;
use App\Actions\Objectives\ToggleObjectiveCompletion;
use App\Actions\Seasons\ResolveUserSeasonCycle;
use App\Enums\HabitType;
use App\Models\Season;
use App\Services\Progression\AuditAccountProgression;
use App\Support\Seasons\SeasonInsightsViewDataFactory;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Concerns\CreatesDiaryEntries;
use Tests\Concerns\CreatesHabits;
use Tests\TestCase;

class ProgressionIntegrityTest extends TestCase
{
    use CreatesDiaryEntries, CreatesHabits, RefreshDatabase;

    public function test_conflicting_editor_receives_409_and_can_explicitly_resubmit_its_preserved_draft(): void
    {
        CarbonImmutable::setTestNow('2026-01-31 12:00:00');
        $user = $this->diaryUserCreatedOn('2026-01-01');
        $this->autosaveDiary($user, '2026-01-30', today: '2026-01-31');
        $user->seasons()->update(['introduced_at' => now(), 'recap_seen_at' => now()]);
        $payload = ['content' => [['type' => 'text', 'text' => 'Editor A historical writing.']], 'language_code' => 'en', 'mood' => 'peaceful', 'mood_group' => 'calm', 'client_revision' => 2, 'expected_revision' => 1];
        $this->actingAs($user)->putJson('/diary/entries/2026-01-30', $payload)->assertOk()->assertJsonPath('entry.clientRevision', 2);
        $payload['content'][0]['text'] = 'Editor B preserved historical draft.';
        $this->putJson('/diary/entries/2026-01-30', $payload)->assertStatus(409)->assertJsonPath('currentRevision', 2)->assertJsonPath('savedText', 'Editor A historical writing.');
        $this->assertSame('Editor A historical writing.', $user->diaryEntries()->sole()->plain_text);
        $payload['expected_revision'] = 2;
        $payload['client_revision'] = 3;
        $this->putJson('/diary/entries/2026-01-30', $payload)->assertOk()->assertJsonPath('entry.clientRevision', 3);
        $this->assertSame('Editor B preserved historical draft.', $user->diaryEntries()->sole()->plain_text);
    }

    public function test_conflict_check_also_protects_first_entry_creation(): void
    {
        CarbonImmutable::setTestNow('2026-01-01 12:00:00');
        $user = $this->diaryUserCreatedOn('2026-01-01');
        $this->introduceDiarySeason($user, '2026-01-01');
        $payload = ['content' => [['type' => 'text', 'text' => 'First editor draft']], 'client_revision' => 1, 'expected_revision' => 0];
        $this->actingAs($user)->putJson('/diary/entries/2026-01-01', $payload)->assertOk();
        $payload['content'][0]['text'] = 'Other editor draft';
        $this->putJson('/diary/entries/2026-01-01', $payload)->assertStatus(409);
        $this->assertSame(1, $user->diaryEntries()->count());
    }

    public function test_intermission_correction_resolves_pending_and_unmaterialized_final_days(): void
    {
        $user = $this->userCreatedOn('2026-01-01');
        $user->update(['season_rollover_preference' => 'manual']);
        $habit = $this->createHabit($user, '2026-01-28');
        $updates = app(UpdateHabitOccurrence::class);
        $updates->toggleBoolean($user, $habit, CarbonImmutable::parse('2026-01-29'), CarbonImmutable::parse('2026-01-29'));
        app(SynchronizeHabitOccurrences::class)->execute($user, CarbonImmutable::parse('2026-01-30'));
        $updates->toggleBoolean($user, $habit, CarbonImmutable::parse('2026-01-28'), CarbonImmutable::parse('2026-02-05'));
        $this->assertSame('missed', $habit->occurrences()->whereDate('occurrence_date', '2026-01-30')->sole()->state->value);
        $this->assertSame(0, $habit->fresh()->current_streak);
        $this->assertSame(0, $habit->occurrences()->whereDate('occurrence_date', '>', '2026-01-30')->count());
        $this->assertSame(1, $user->seasons()->count());
    }

    public function test_intermission_materializes_a_missing_final_required_day_without_creating_gap_rows(): void
    {
        $user = $this->userCreatedOn('2026-01-01');
        $user->update(['season_rollover_preference' => 'manual']);
        $habit = $this->createHabit($user, '2026-01-28');
        app(UpdateHabitOccurrence::class)->toggleBoolean($user, $habit, CarbonImmutable::parse('2026-01-29'), CarbonImmutable::parse('2026-01-29'));
        $this->assertFalse($habit->occurrences()->whereDate('occurrence_date', '2026-01-30')->exists());
        app(UpdateHabitOccurrence::class)->toggleBoolean($user, $habit, CarbonImmutable::parse('2026-01-28'), CarbonImmutable::parse('2026-02-05'));
        $this->assertSame('missed', $habit->occurrences()->whereDate('occurrence_date', '2026-01-30')->sole()->state->value);
        $this->assertSame(0, $habit->fresh()->current_streak);
        $this->assertFalse($habit->occurrences()->whereDate('occurrence_date', '>', '2026-01-30')->exists());
    }

    public function test_historical_objective_keeps_actual_timestamp_and_attributes_sp_to_original_season(): void
    {
        CarbonImmutable::setTestNow('2026-01-01 12:00:00');
        $user = $this->userCreatedOn('2026-01-01');
        $season = app(ResolveUserSeasonCycle::class)->execute($user)->latestSeason;
        $objective = app(CreateObjective::class)->execute($user, $season, 'Historical outcome');
        CarbonImmutable::setTestNow('2026-01-31 12:00:00');
        app(ResolveUserSeasonCycle::class)->execute($user);
        app(ToggleObjectiveCompletion::class)->execute($objective);
        $this->assertSame('2026-01-31', $objective->fresh()->completed_at->toDateString());
        $this->assertSame('2026-01-30', $objective->fresh()->completed_on->toDateString());
        $insights = app(SeasonInsightsViewDataFactory::class)->make($season->fresh(), CarbonImmutable::today());
        $this->assertSame(300, $insights['timeline'][29]['cumulativeSp']);
        DB::table('objectives')->where('id', $objective->id)->update(['completed_on' => null]);
        $legacy = app(SeasonInsightsViewDataFactory::class)->make($season->fresh(), CarbonImmutable::today());
        $this->assertSame(300, $legacy['timeline'][29]['cumulativeSp']);
    }

    public function test_numeric_values_are_normalized_before_completion_and_persistence(): void
    {
        $user = $this->userCreatedOn('2026-01-01');
        $habit = $this->createHabit($user, '2026-01-29', type: HabitType::Numeric, target: '1', unit: 'units');
        app(UpdateHabitOccurrence::class)->saveNumericValue($user, $habit, CarbonImmutable::parse('2026-01-30'), '0.9999', CarbonImmutable::parse('2026-01-31'));
        $occurrence = $habit->occurrences()->whereDate('occurrence_date', '2026-01-30')->sole();
        $this->assertSame('1.000', $occurrence->numeric_value);
        $this->assertSame('completed', $occurrence->state->value);
        $this->assertSame(4, $occurrence->earned_sp);
    }

    public function test_content_only_edit_reconciles_a_drifted_total_and_supported_but_wrong_rank(): void
    {
        $user = $this->diaryUserCreatedOn('2026-01-01');
        $entry = $this->autosaveDiary($user, '2026-01-29');
        app(ResolveUserSeasonCycle::class)->execute($user, CarbonImmutable::parse('2026-01-31'));
        DB::table('seasons')->where('id', $entry->season_id)->update(['season_points' => 11, 'rank' => 'legend']);
        $this->autosaveDiary($user, '2026-01-29', text: 'Corrected writing remains complete.', revision: 2, today: '2026-01-31');
        $season = $entry->season()->firstOrFail();
        $this->assertSame(4, $season->season_points);
        $this->assertSame('bronze_i', $season->rank);
    }

    public function test_audit_is_non_persistent_and_explicit_repair_is_repeatable(): void
    {
        CarbonImmutable::setTestNow('2026-01-31 12:00:00');
        $user = $this->userCreatedOn('2026-01-01');
        $habit = $this->createHabit($user, '2026-01-29');
        app(UpdateHabitOccurrence::class)->toggleBoolean($user, $habit, CarbonImmutable::parse('2026-01-29'));
        $occurrence = $habit->occurrences()->whereDate('occurrence_date', '2026-01-29')->sole();
        DB::table('habit_occurrences')->where('id', $occurrence->id)->update(['earned_sp' => 999, 'streak_after' => 100]);
        DB::table('seasons')->where('id', $occurrence->season_id)->update(['season_points' => 999, 'rank' => 'legend']);
        $audit = app(AuditAccountProgression::class);
        $this->assertFalse($audit->execute($user)['consistent']);
        $this->assertSame(999, $occurrence->fresh()->earned_sp);
        $this->artisan('achelife:progression', ['--repair' => true, '--json' => true])->assertSuccessful();
        $this->assertSame(4, $occurrence->fresh()->earned_sp);
        $this->assertTrue($audit->execute($user)['consistent']);
        $this->artisan('achelife:progression', ['--json' => true])->assertSuccessful();
    }

    public function test_mid_replay_failure_rolls_back_content_snapshots_and_balance(): void
    {
        $user = $this->diaryUserCreatedOn('2026-01-01');
        $entry = $this->autosaveDiary($user, '2026-01-01');
        Season::updating(function (Season $season): void {
            if ($season->isDirty('season_points')) {
                throw new RuntimeException('Simulated persistence failure');
            }
        });
        try {
            app(AutosaveDiaryEntry::class)->execute($user, CarbonImmutable::parse('2026-01-01'), ['content' => [['type' => 'text', 'text' => 'draft']], 'client_revision' => 2], CarbonImmutable::parse('2026-01-02'));
            $this->fail('The injected failure must interrupt the mutation');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated persistence failure', $exception->getMessage());
        }
        $this->assertSame(1, $entry->fresh()->client_revision);
        $this->assertSame(4, $entry->fresh()->earned_sp);
        $this->assertSame(4, $entry->season()->firstOrFail()->season_points);
    }
}
