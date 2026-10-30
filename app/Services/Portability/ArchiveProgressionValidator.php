<?php

// Independently verifies format-13 reward semantics without mutating the archive or live database.
// Depends on stored historical inputs and existing calculators; earlier formats use their explicit restore rebuild adapter.

namespace App\Services\Portability;

use App\Enums\HabitDifficulty;
use App\Enums\LawSeverity;
use App\Exceptions\InvalidAccountArchive;
use App\Services\Diary\DiaryRewardCalculator;
use App\Services\Habits\HabitRewardCalculator;
use App\Services\Habits\NormalizeHabitNumericValue;
use App\Services\Objectives\ObjectiveRewardCalculator;
use App\Services\Seasons\SeasonRankCalculator;
use App\Support\Diary\DiaryMoodCatalog;
use Carbon\CarbonImmutable;
use Throwable;

class ArchiveProgressionValidator
{
    public function __construct(
        private readonly ArchiveReader $reader,
        private readonly HabitRewardCalculator $habitRewards,
        private readonly DiaryRewardCalculator $diaryRewards,
        private readonly ObjectiveRewardCalculator $objectiveRewards,
        private readonly SeasonRankCalculator $ranks,
        private readonly NormalizeHabitNumericValue $numericValues,
        private readonly DiaryMoodCatalog $moods,
    ) {}

    public function validate(string $path, array $manifest): void
    {
        if ((int) $manifest['archive_format_version'] < 13) {
            return;
        }
        try {
            $seasons = collect(iterator_to_array($this->reader->rows($path, 'tables/seasons.ndjson')))->sortBy('season_number')->keyBy('id');
            foreach ($seasons as $season) {
                if ($season['finalized_at'] !== null) {
                    $this->require((string) $season['rank'] === $this->ranks->calculate((int) $season['season_points'])->key, 'Season Rank');
                }
            }
            $habits = collect(iterator_to_array($this->reader->rows($path, 'tables/habits.ndjson')))->keyBy('id');
            $this->validateHabits($path, $habits->all(), (string) $manifest['created_local_date']);
            $this->validateDiary($path, $seasons->all(), (string) $manifest['created_local_date']);
            $this->validateObjectives($path, $seasons->all());
            $this->validateViolations($path);
            $this->validateTasks($path);
        } catch (InvalidAccountArchive $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new InvalidAccountArchive('Progression inputs cannot be verified: '.$exception->getMessage(), previous: $exception);
        }
    }

    private function validateHabits(string $path, array $habits, string $createdDate): void
    {
        $groups = [];
        foreach ($this->reader->rows($path, 'tables/habit_occurrences.ndjson') as $row) {
            $this->require($row['occurrence_date'] <= $createdDate, 'Habit activity date');
            $groups[$row['habit_id']][] = array_intersect_key($row, array_flip(['occurrence_date', 'state', 'difficulty_snapshot', 'base_reward', 'streak_after', 'reward_multiplier', 'earned_sp', 'numeric_value', 'target_snapshot']));
        }
        foreach ($habits as $habitId => $habit) {
            if (! isset($groups[$habitId])) {
                $this->require((int) $habit['current_streak'] === 0, 'Empty Habit current streak');
            }
        }
        foreach ($groups as $habitId => $rows) {
            usort($rows, fn ($left, $right) => strcmp($left['occurrence_date'], $right['occurrence_date']));
            $streak = 0;
            foreach ($rows as $row) {
                $base = HabitDifficulty::from($row['difficulty_snapshot'])->baseReward();
                $this->require((int) $row['base_reward'] === $base, 'Habit base reward');
                if ($habits[$habitId]['type'] === 'numeric' && $row['numeric_value'] !== null && $row['state'] !== 'skipped') {
                    $value = $this->numericValues->execute((string) $row['numeric_value']);
                    $reachesTarget = $this->numericValues->reachesTarget($value, (string) $row['target_snapshot']);
                    $this->require($reachesTarget === ($row['state'] === 'completed'), 'Numeric Habit completion');
                }
                $streak = match ($row['state']) {
                    'completed' => $streak + 1, 'missed' => 0, 'skipped', 'pending', null => $streak,
                };
                $reward = $row['state'] === 'completed' ? $this->habitRewards->calculate($base, $streak) : ['points' => 0, 'multiplier' => 0];
                $this->require((int) $row['streak_after'] === $streak, 'Habit streak');
                $this->require((int) $row['earned_sp'] === $reward['points'] && (float) $row['reward_multiplier'] === (float) $reward['multiplier'], 'Habit reward snapshot');
            }
            $this->require((int) $habits[$habitId]['current_streak'] === $streak, 'Habit current streak');
        }
    }

    private function validateDiary(string $path, array $seasons, string $createdDate): void
    {
        $entries = [];
        foreach ($this->reader->rows($path, 'tables/diary_entries.ndjson') as $row) {
            $this->require($row['entry_date'] <= $createdDate && ! isset($entries[$row['entry_date']]), 'Diary activity date');
            $nodes = is_array($row['content']) ? $row['content'] : json_decode($row['content'], true, 512, JSON_THROW_ON_ERROR);
            $plainText = implode('', array_map(fn ($node) => $node['type'] === 'mention' ? '@'.$node['label'] : $node['text'], $nodes));
            $this->moods->assertPair($row['mood_group'], $row['mood']);
            $completed = mb_strlen(trim($plainText)) >= 20 && $row['language_code'] !== null && $row['mood'] !== null && $row['mood_group'] !== null;
            $this->require((bool) $row['is_completed'] === $completed, 'Diary completion');
            $this->require($row['plain_text'] === $plainText && (int) $row['valid_character_count'] === mb_strlen(trim($plainText)), 'Diary readable content');
            $entries[$row['entry_date']] = array_intersect_key($row, array_flip(['is_completed', 'streak_after', 'earned_sp', 'reward_multiplier']));
        }
        $carry = 0;
        foreach ($seasons as $season) {
            $streak = $carry;
            $carry = 0;
            for ($date = CarbonImmutable::parse($season['start_date']); $date->toDateString() <= min($season['end_date'], $createdDate); $date = $date->addDay()) {
                $row = $entries[$date->toDateString()] ?? null;
                if ($row !== null && $row['is_completed']) {
                    $streak++;
                    $reward = $this->diaryRewards->calculate($streak);
                } else {
                    if ($date->toDateString() < $createdDate) {
                        $streak = 0;
                    }
                    $reward = ['points' => 0, 'multiplier' => 0];
                }
                if ($row !== null) {
                    $this->require((int) $row['streak_after'] === $streak, 'Diary streak');
                    $this->require((int) $row['earned_sp'] === $reward['points'] && (float) $row['reward_multiplier'] === (float) $reward['multiplier'], 'Diary reward snapshot');
                }
                if ($date->toDateString() === $season['end_date']) {
                    $carry = $row !== null && $row['is_completed'] ? $streak : 0;
                }
            }
        }
    }

    private function validateObjectives(string $path, array $seasons): void
    {
        $groups = [];
        foreach ($this->reader->rows($path, 'tables/objectives.ndjson') as $row) {
            if ($row['deleted_at'] === null) {
                $groups[$row['season_id']][] = $row;
            }
        }
        foreach ($groups as $seasonId => $rows) {
            $this->require(count($rows) <= 3, 'Objective count');
            $reward = $this->objectiveRewards->rewardPerObjective(count($rows));
            foreach ($rows as $row) {
                $this->require($row['completed_at'] === null ? $row['earned_sp'] === null : (int) $row['earned_sp'] === $reward, 'Objective reward snapshot');
                if ($row['completed_on'] !== null) {
                    $this->require($row['completed_at'] !== null && $row['completed_on'] >= $seasons[$seasonId]['start_date'] && $row['completed_on'] <= $seasons[$seasonId]['end_date'], 'Objective activity date');
                }
            }
        }
    }

    private function validateViolations(string $path): void
    {
        $groups = [];
        foreach ($this->reader->rows($path, 'tables/violations.ndjson') as $row) {
            $groups[$row['law_id'].':'.$row['season_id']][] = $row;
        }
        foreach ($groups as $rows) {
            usort($rows, fn ($left, $right) => [$left['violation_date'], $left['created_at'], $left['id']] <=> [$right['violation_date'], $right['created_at'], $right['id']]);
            foreach ($rows as $index => $row) {
                $base = LawSeverity::from($row['severity_snapshot'])->basePenalty();
                $this->require((int) $row['base_penalty_snapshot'] === $base && (int) $row['sequence_number'] === $index + 1 && (int) $row['penalty_sp'] === $base * ($index + 1), 'Constitution penalty snapshot');
            }
        }
    }

    private function validateTasks(string $path): void
    {
        foreach ($this->reader->rows($path, 'tables/tasks.ndjson') as $row) {
            if ($row['reward_season_id'] === null) {
                continue;
            }
            $important = (bool) $row['importance_at_completion'];
            $base = $row['completion_timing'] === 'early' ? ($important ? 16 : 2) : ($important ? 8 : 4);
            $expected = $row['completion_timing'] === 'late' ? intdiv($base, 2) : $base;
            $this->require($row['completed_at'] !== null && $row['importance_at_completion'] !== null && in_array($row['completion_timing'], ['early', 'on_time', 'late'], true) && (int) $row['earned_sp'] === $expected, 'Task reward snapshot');
        }
    }

    private function require(bool $valid, string $subject): void
    {
        if (! $valid) {
            throw new InvalidAccountArchive($subject.' is inconsistent. Audit and repair progression before exporting.');
        }
    }
}
