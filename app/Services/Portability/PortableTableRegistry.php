<?php

// Maintains versioned account portability; depends on explicit legacy adapters and verified progression snapshots for format 13.

namespace App\Services\Portability;

use App\Data\Portability\PortableTableDefinition;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class PortableTableRegistry
{
    /** @return list<PortableTableDefinition> */
    public function definitions(?int $formatVersion = null): array
    {
        $formatVersion ??= AccountArchiveExporter::FORMAT_VERSION;

        return [
            $this->table('users', 'settings', ['id', 'name', 'timezone', 'calendar_started_on', 'season_rollover_preference', 'hold_next_season', 'money_preset_pack_version']),
            $this->table('seasons', 'seasons', ['id', 'user_id', 'season_number', 'start_date', 'end_date', 'season_points', 'rank', 'introduced_at', 'finalized_at', 'reflection', 'recap_seen_at', 'created_at', 'updated_at']),
            $this->table('season_intermissions', 'seasons', ['id', 'user_id', 'after_season_id', 'reason', 'started_on', 'ended_before', 'created_at', 'updated_at'], ['after_season_id' => 'seasons']),
            ...($formatVersion >= 4 ? [
                $this->table('task_folders', 'tasks', ['id', 'user_id', 'name', ...($formatVersion >= 8 ? ['color'] : []), 'position', 'archived_at', 'created_at', 'updated_at']),
                $this->table('task_projects', 'tasks', ['id', 'user_id', 'task_folder_id', 'name', ...($formatVersion >= 8 ? ['color'] : []), 'position', 'archived_at', 'created_at', 'updated_at'], ['task_folder_id' => 'task_folders']),
            ] : []),
            $this->table(
                'task_series',
                'tasks',
                ['id', 'user_id', 'task_project_id', 'title', 'notes', 'important', 'recurrence_type', 'weekdays', 'subtask_template', 'starts_on', 'ends_before', 'materialized_through', 'created_at', 'updated_at'],
                $formatVersion >= 4 ? ['task_project_id' => 'task_projects'] : [],
            ),
            $this->child('task_series_exclusions', 'tasks', ['id', 'task_series_id', 'occurrence_date', 'created_at', 'updated_at'], 'task_series', 'task_series_id'),
            $this->table(
                'tasks',
                'tasks',
                ['id', 'user_id', 'task_series_id', 'task_project_id', 'title', 'notes', 'position', 'scheduled_date', 'occurrence_date', 'important', 'recurrence_type_snapshot', 'recurrence_weekdays_snapshot', 'completed_at', 'completion_timing', 'importance_at_completion', 'earned_sp', 'reward_season_id', 'created_at', 'updated_at'],
                ['task_series_id' => 'task_series', 'reward_season_id' => 'seasons', ...($formatVersion >= 4 ? ['task_project_id' => 'task_projects'] : [])],
            ),
            $this->child('subtasks', 'tasks', ['id', 'task_id', 'title', 'position', 'completed_at', 'created_at', 'updated_at'], 'tasks', 'task_id'),
            $this->child('task_reschedules', 'tasks', ['id', 'task_id', 'from_date', 'to_date', 'rescheduled_at'], 'tasks', 'task_id'),
            ...($formatVersion >= 5 ? [
                $this->table('task_focus_sessions', 'tasks', ['id', 'user_id', 'task_id', 'started_at', 'ended_at', 'accumulated_seconds', 'state', 'source', 'active_marker', 'created_at', 'updated_at'], ['task_id' => 'tasks']),
                $this->child('task_focus_intervals', 'tasks', ['id', 'task_focus_session_id', 'started_at', 'ended_at', 'created_at', 'updated_at'], 'task_focus_sessions', 'task_focus_session_id'),
            ] : []),
            $this->table('habits', 'habits', ['id', 'user_id', 'name', 'icon', 'type', 'unit', 'starts_on', 'synchronized_through', 'current_streak', 'inactive_on', 'archived_at', 'deleted_at', 'created_at', 'updated_at']),
            $this->child('habit_definition_versions', 'habits', ['id', 'habit_id', 'effective_from', 'difficulty', 'schedule_type', 'weekdays', 'flexible', 'numeric_target', 'created_at', 'updated_at'], 'habits', 'habit_id'),
            $this->table('habit_occurrences', 'habits', ['id', 'user_id', 'habit_id', 'season_id', 'occurrence_date', 'occurrence_kind', 'state', 'numeric_value', 'target_snapshot', 'difficulty_snapshot', 'schedule_type_snapshot', 'schedule_weekdays_snapshot', 'flexible_snapshot', 'base_reward', 'streak_after', 'reward_multiplier', 'earned_sp', 'resolved_at', 'created_at', 'updated_at'], ['habit_id' => 'habits', 'season_id' => 'seasons']),
            $this->table('habit_settings', 'settings', ['user_id', 'calendar_labels', 'created_at', 'updated_at'], identityColumn: null),
            $this->table('people', 'diary', ['id', 'user_id', 'name', 'nickname', 'note', 'archived_at', 'created_at', 'updated_at']),
            $this->table('diary_entries', 'diary', ['id', 'user_id', 'season_id', 'entry_date', 'content', 'plain_text', 'valid_character_count', 'language_code', 'language_name_snapshot', 'mood', 'mood_group', 'is_completed', 'streak_after', 'reward_multiplier', 'earned_sp', 'client_revision', 'created_at', 'updated_at'], ['season_id' => 'seasons']),
            $this->child('diary_entry_mentions', 'diary', ['id', 'diary_entry_id', 'person_id', 'node_index', 'display_text', 'created_at', 'updated_at'], 'diary_entries', 'diary_entry_id', ['person_id' => 'people']),
            $this->table('diary_settings', 'settings', ['user_id', 'languages', 'created_at', 'updated_at'], identityColumn: null),
            $this->table('laws', 'constitution', ['id', 'user_id', 'name', 'severity', 'created_on', 'archived_at', 'created_at', 'updated_at']),
            $this->table('violations', 'constitution', ['id', 'user_id', 'law_id', 'season_id', 'violation_date', 'severity_snapshot', 'base_penalty_snapshot', 'sequence_number', 'penalty_sp', 'created_at', 'updated_at'], ['law_id' => 'laws', 'season_id' => 'seasons']),
            $this->table('objectives', 'objectives', ['id', 'user_id', 'season_id', 'title', 'creation_order', 'completed_at', ...($formatVersion >= 13 ? ['completed_on'] : []), 'earned_sp', 'deleted_at', 'created_at', 'updated_at'], ['season_id' => 'seasons']),
            $this->table('money_accounts', 'money', ['id', 'user_id', 'name', 'currency', 'initial_balance_minor', 'theme_index', 'visual_identifier', 'archived_at', 'created_at', 'updated_at']),
            $this->table('money_categories', 'money', ['id', 'user_id', 'type', 'name', 'color', 'preset_key', 'archived_at', 'created_at', 'updated_at']),
            $this->table('money_subcategories', 'money', ['id', 'user_id', 'category_id', 'name', 'preset_key', 'archived_at', 'created_at', 'updated_at'], ['category_id' => 'money_categories']),
            ...($formatVersion >= 3 ? [
                $this->table('money_merchants', 'money', ['id', 'user_id', 'name', 'normalized_name', 'archived_at', 'created_at', 'updated_at']),
                $this->table('money_tags', 'money', ['id', 'user_id', 'name', 'normalized_name', 'color', 'archived_at', 'created_at', 'updated_at']),
            ] : []),
            $this->table('money_subscriptions', 'subscriptions', ['id', 'user_id', 'name', 'amount_minor', 'account_id', 'category_id', 'subcategory_id', 'note', 'starts_on', 'materialize_from', 'ends_on', 'recurrence', 'payment_mode', 'status', 'anchor_day', 'paused_at', 'ended_at', 'created_at', 'updated_at'], ['account_id' => 'money_accounts', 'category_id' => 'money_categories', 'subcategory_id' => 'money_subcategories']),
            $this->table(
                'money_transactions',
                'money',
                ['id', 'user_id', 'type', 'amount_minor', 'fee_minor', 'account_id', 'destination_account_id', 'category_id', 'subcategory_id', ...($formatVersion >= 3 ? ['merchant_id'] : []), ...($formatVersion >= 12 ? ['person_id'] : []), 'transaction_date', 'note', 'created_at', 'updated_at'],
                ['account_id' => 'money_accounts', 'destination_account_id' => 'money_accounts', 'category_id' => 'money_categories', 'subcategory_id' => 'money_subcategories', ...($formatVersion >= 3 ? ['merchant_id' => 'money_merchants'] : []), ...($formatVersion >= 12 ? ['person_id' => 'people'] : [])],
            ),
            ...($formatVersion >= 3 ? [
                $this->table('money_transaction_tags', 'money', ['id', 'user_id', 'transaction_id', 'tag_id', 'created_at', 'updated_at'], ['transaction_id' => 'money_transactions', 'tag_id' => 'money_tags']),
            ] : []),
            ...($formatVersion >= 2 ? [
                $this->table('money_debts', 'debts', ['id', 'user_id', 'person_id', 'direction', 'original_amount_minor', 'currency', 'opened_on', 'due_on', 'note', 'opening_transaction_id', 'created_at', 'updated_at'], ['person_id' => 'people', 'opening_transaction_id' => 'money_transactions']),
                $this->table('money_debt_settlements', 'debts', ['id', 'user_id', 'debt_id', 'type', 'amount_minor', 'settled_on', 'note', 'transaction_id', 'created_at', 'updated_at'], ['debt_id' => 'money_debts', 'transaction_id' => 'money_transactions']),
            ] : []),
            $this->table('money_subscription_occurrences', 'subscriptions', ['id', 'user_id', 'subscription_id', 'due_date', 'amount_minor', 'account_id', 'category_id', 'subcategory_id', 'note', 'payment_mode', 'status', 'transaction_id', 'paid_at', 'skipped_at', 'automatic_retry_blocked_at', 'created_at', 'updated_at'], ['subscription_id' => 'money_subscriptions', 'account_id' => 'money_accounts', 'category_id' => 'money_categories', 'subcategory_id' => 'money_subcategories', 'transaction_id' => 'money_transactions']),
            $this->table('today_settings', 'settings', ['user_id', 'show_flexible_habits', 'show_upcoming_tasks', 'created_at', 'updated_at'], identityColumn: null),
            ...($formatVersion >= 10 ? [
                $this->table('appearance_settings', 'settings', ['user_id', 'surface_style', 'background_mime', 'background_hash', 'background_bytes', 'light_accent', 'dark_accent', 'created_at', 'updated_at'], identityColumn: null),
                $this->table('appearance_background_chunks', 'settings', ['id', 'user_id', 'sequence', 'base64_data']),
            ] : []),
        ];
    }

    /** @return array<string, PortableTableDefinition> */
    public function keyedDefinitions(?int $formatVersion = null): array
    {
        $keyed = [];

        foreach ($this->definitions($formatVersion) as $definition) {
            $keyed[$definition->name] = $definition;
        }

        return $keyed;
    }

    /** @param array<string, list<int>> $ownedIds */
    public function queryForUser(PortableTableDefinition $definition, int $userId, array $ownedIds): Builder
    {
        $query = DB::table($definition->name)->select($definition->columns);

        if ($definition->name === 'users') {
            return $query->where('id', $userId);
        }

        if ($definition->isDirectlyUserOwned()) {
            return $query->where('user_id', $userId);
        }

        return $query->whereIn(
            $definition->ownerForeignKey,
            $ownedIds[$definition->ownerTable] ?? [],
        );
    }

    /**
     * @param  list<string>  $columns
     * @param  array<string, string>  $foreignKeys
     */
    private function table(string $name, string $module, array $columns, array $foreignKeys = [], ?string $identityColumn = 'id'): PortableTableDefinition
    {
        return new PortableTableDefinition($name, $module, $columns, $foreignKeys, $identityColumn);
    }

    /**
     * @param  list<string>  $columns
     * @param  array<string, string>  $foreignKeys
     */
    private function child(string $name, string $module, array $columns, string $ownerTable, string $ownerForeignKey, array $foreignKeys = []): PortableTableDefinition
    {
        return new PortableTableDefinition(
            $name,
            $module,
            $columns,
            [$ownerForeignKey => $ownerTable, ...$foreignKeys],
            ownerTable: $ownerTable,
            ownerForeignKey: $ownerForeignKey,
        );
    }
}
