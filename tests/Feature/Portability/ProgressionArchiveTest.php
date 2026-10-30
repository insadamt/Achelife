<?php

// Guards strict progression verification for new archives and recoverable adapters for previously valid formats.
// Depends on checksummed ZIP fixtures, legacy table definitions, and transactional restore/rebuild.

namespace Tests\Feature\Portability;

use App\Actions\Habits\UpdateHabitOccurrence;
use App\Actions\Portability\RestoreAccountArchive;
use App\Data\Portability\AccountRestoreRequest;
use App\Exceptions\InvalidAccountArchive;
use App\Models\User;
use App\Services\Portability\AccountArchiveExporter;
use App\Services\Portability\AccountArchiveValidator;
use App\Services\Seasons\SeasonRankCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesHabits;
use Tests\Concerns\NormalizesLegacyArchiveFixtures;
use Tests\TestCase;
use ZipArchive;

class ProgressionArchiveTest extends TestCase
{
    use CreatesHabits, NormalizesLegacyArchiveFixtures, RefreshDatabase;

    private function sourceAccount(): User
    {
        CarbonImmutable::setTestNow('2026-01-31 12:00:00');
        $user = $this->userCreatedOn('2026-01-01');
        $habit = $this->createHabit($user, '2026-01-29');
        app(UpdateHabitOccurrence::class)->toggleBoolean($user, $habit, CarbonImmutable::parse('2026-01-29'));

        return $user;
    }

    public function test_new_archives_reject_wrong_rewards_even_when_balances_and_checksums_match(): void
    {
        $source = $this->sourceAccount();
        $path = app(AccountArchiveExporter::class)->export($source);
        try {
            $this->rewriteRewardSnapshot($path, AccountArchiveExporter::FORMAT_VERSION);
            $this->expectException(InvalidAccountArchive::class);
            $this->expectExceptionMessage('Habit reward snapshot');
            app(AccountArchiveValidator::class)->validate($path);
        } finally {
            @unlink($path);
        }
    }

    #[DataProvider('legacyFormats')]
    public function test_legacy_archives_preserve_inputs_and_rebuild_unverified_reward_snapshots(int $format): void
    {
        $source = $this->sourceAccount();
        $path = app(AccountArchiveExporter::class)->export($source);
        $target = User::factory()->create(['onboarding_step' => 'path', 'onboarding_completed_at' => null]);
        try {
            $this->rewriteRewardSnapshot($path, $format);
            $archive = app(AccountArchiveValidator::class)->validate($path);
            app(RestoreAccountArchive::class)->execute($target, $archive, new AccountRestoreRequest(freshInstall: true));
            $restored = $target->habitOccurrences()->whereDate('occurrence_date', '2026-01-29')->sole();
            $this->assertSame('completed', $restored->state->value);
            $this->assertSame(4, $restored->earned_sp);
            $this->assertSame('Test Habit', $target->habits()->sole()->name);
            $this->assertSame(4, $restored->season->season_points);
            $reexported = app(AccountArchiveExporter::class)->export($target);
            try {
                app(AccountArchiveValidator::class)->validate($reexported);
            } finally {
                @unlink($reexported);
            }
        } finally {
            @unlink($path);
        }
    }

    public static function legacyFormats(): array
    {
        return [[1], [12]];
    }

    private function rewriteRewardSnapshot(string $path, int $format): void
    {
        $zip = new ZipArchive;
        $zip->open($path);
        $entries = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            if ($name !== 'checksums.json') {
                $entries[$name] = $zip->getFromIndex($index);
            }
        }
        $zip->close();
        $manifest = json_decode($entries['manifest.json'], true, 512, JSON_THROW_ON_ERROR);
        $manifest['archive_format_version'] = $format;
        $entries['manifest.json'] = json_encode($manifest, JSON_THROW_ON_ERROR);
        $this->normalizeLegacyArchiveFixture($entries);
        $affectedSeason = null;
        $rows = [];
        foreach (array_filter(explode("\n", $entries['tables/habit_occurrences.ndjson'])) as $line) {
            $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            if ($row['state'] === 'completed') {
                $row['earned_sp'] = 999;
                $affectedSeason = $row['season_id'];
            }
            $rows[] = json_encode($row, JSON_THROW_ON_ERROR);
        }
        $entries['tables/habit_occurrences.ndjson'] = implode("\n", $rows)."\n";
        $rows = [];
        foreach (array_filter(explode("\n", $entries['tables/seasons.ndjson'])) as $line) {
            $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            if ($row['id'] === $affectedSeason) {
                $row['season_points'] = 999;
                $row['rank'] = app(SeasonRankCalculator::class)->calculate(999)->key;
            }
            $rows[] = json_encode($row, JSON_THROW_ON_ERROR);
        }
        $entries['tables/seasons.ndjson'] = implode("\n", $rows)."\n";
        $checksums = [];
        foreach ($entries as $name => $data) {
            $checksums[$name] = hash('sha256', $data);
        }
        $entries['checksums.json'] = json_encode($checksums, JSON_THROW_ON_ERROR);
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($entries as $name => $data) {
            $zip->addFromString($name, $data);
        }
        $zip->close();
    }
}
