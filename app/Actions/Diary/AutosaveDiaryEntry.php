<?php

// Persists revision-guarded Diary corrections and rewards atomically; depends on dated Seasons, content validation, and downstream streak replay.

namespace App\Actions\Diary;

use App\Exceptions\DiaryEntryConflict;
use App\Models\DiaryEntry;
use App\Models\DiarySetting;
use App\Models\User;
use App\Services\Calendar\UserCalendar;
use App\Services\Diary\DiaryContentNormalizer;
use App\Services\Progression\ReconcileSeasonProgression;
use App\Services\Seasons\ResolveEditableSeason;
use App\Support\Diary\DiaryLanguageCatalog;
use App\Support\Diary\DiaryMoodCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AutosaveDiaryEntry
{
    public function __construct(
        private readonly ResolveEditableSeason $resolveEditableSeason,
        private readonly DiaryContentNormalizer $contentNormalizer,
        private readonly DiaryLanguageCatalog $languageCatalog,
        private readonly DiaryMoodCatalog $moodCatalog,
        private readonly RecalculateDiaryProgression $recalculateProgression,
        private readonly ReconcileSeasonProgression $reconcileSeason,
        private readonly UserCalendar $userCalendar,
    ) {}

    /** @param array<string, mixed> $data */
    public function execute(User $user, CarbonImmutable $date, array $data, ?CarbonImmutable $today = null): DiaryEntry
    {
        $calendarToday = ($today ?? $this->userCalendar->today($user))->startOfDay();
        $season = $this->resolveEditableSeason->execute($user, $date, $calendarToday, 'date');
        $normalized = $this->contentNormalizer->normalize($user, $data['content']);
        $languageCode = $data['language_code'] ?? null;
        $language = $languageCode === null ? null : $this->languageCatalog->get($languageCode);
        $this->moodCatalog->assertPair($data['mood_group'] ?? null, $data['mood'] ?? null);

        $entry = DB::transaction(function () use ($user, $season, $date, $data, $normalized, $languageCode, $language, $calendarToday): DiaryEntry {
            $entry = DiaryEntry::query()
                ->where('user_id', $user->id)
                ->whereDate('entry_date', $date)
                ->lockForUpdate()
                ->first();
            $incomingRevision = (int) $data['client_revision'];

            if (array_key_exists('expected_revision', $data) && (int) $data['expected_revision'] !== ($entry?->client_revision ?? 0)) {
                throw new DiaryEntryConflict($entry?->client_revision ?? 0, $entry?->plain_text ?? '');
            }

            if ($entry !== null && $incomingRevision <= $entry->client_revision) {
                return $entry;
            }

            $this->assertLanguageSelectable($user, $languageCode, $entry);
            $attributes = [
                'season_id' => $season->id,
                'content' => $normalized->nodes,
                'plain_text' => $normalized->plainText,
                'valid_character_count' => $normalized->characterCount,
                'language_code' => $languageCode,
                'language_name_snapshot' => $language['name'] ?? null,
                'mood' => $data['mood'] ?? null,
                'mood_group' => $data['mood_group'] ?? null,
                'is_completed' => $normalized->characterCount >= 20
                    && $languageCode !== null
                    && ($data['mood'] ?? null) !== null
                    && ($data['mood_group'] ?? null) !== null,
                'client_revision' => $incomingRevision,
            ];

            $completionChanged = $entry === null || $entry->is_completed !== $attributes['is_completed'];
            if ($entry === null) {
                $entry = $user->diaryEntries()->create(['entry_date' => $date->toDateString(), ...$attributes]);
            } else {
                $entry->update($attributes);
            }

            $entry->mentions()->delete();
            $entry->mentions()->createMany($normalized->mentions);
            if ($completionChanged) {
                $this->recalculateProgression->execute($user, $season, $calendarToday);
            } else {
                $this->reconcileSeason->execute($season);
            }

            return $entry;
        }, 3);

        return $entry->refresh()->load('mentions.person');
    }

    private function assertLanguageSelectable(User $user, ?string $languageCode, ?DiaryEntry $entry): void
    {
        if ($languageCode === null || $entry?->language_code === $languageCode) {
            return;
        }

        $languages = DiarySetting::query()->where('user_id', $user->id)->value('languages') ?? [];
        $languages = is_string($languages) ? json_decode($languages, true, flags: JSON_THROW_ON_ERROR) : $languages;

        if (! in_array($languageCode, $languages, true)) {
            throw ValidationException::withMessages(['language_code' => 'Add this language in Diary settings before selecting it.']);
        }
    }
}
