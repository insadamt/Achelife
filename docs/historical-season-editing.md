This file defines historical Season corrections and their verification checklist. It depends on persisted Season boundaries, existing reward snapshots, and each module's progression engine so corrections preserve attribution and account archive compatibility.

# Historical Season editing

Completed Seasons allow corrections without a separate unlock action. Their original dates, numbering, finalization timestamp, and recap acknowledgement stay intact.

- **Objectives:** add, rename, delete, complete, or undo Objectives in a completed Season. Keep the three-Objective maximum and rebalance the original Season's Objective rewards. The current Season's definition window still closes after Day 7.
- **Habits:** select a Season on the Habits page to edit Boolean outcomes, skips, Numeric values, and eligible Flexible extras. Historical edits use the definitions and snapshots belonging to those dates. Recalculate that Habit's streak and exact SP through every subsequent Season. Archived and deleted Habits retain their existing lifecycle restrictions.
- **Diary:** select any available historical date, including during an intermission. Preserve autosave revision ordering, content validation, mentions, language, and mood rules. Replay writing streaks and rewards from the affected Season through later Seasons, skipping intermission gaps.
- **Constitution:** select a Season to record, correct, or delete its violations. Corrections stay within the original Season. Recalculate the affected Law's sequence and exact penalty delta there. Dates before Law creation and new violations on archived Laws remain unavailable.
- **Tasks:** mark a historical completion incomplete to reverse its exact reward in the original Season. Edit or delete the reopened Task using the existing workflow. Completing it again uses the Season in which the new completion occurs.

Each source edit recalculates its dependent rewards and reconciles affected Season totals from all module records. Reconciliation also refreshes finalized Rank when SP is unchanged; closeout and statistics read the corrected records. Habit and Diary corrections may change later Season rewards when a streak multiplier changes. Diary refreshes shared progress and calendar data after historical autosaves.

Future dates, dates before account or Habit creation, and dates outside persisted Seasons stay unavailable. Historical corrections during an intermission do not start a new Season or create gap activity. Season selection remains scoped to the current profile.

## Compatibility

The integrity follow-up adds a nullable Objective activity date and advances new exports to format 13. Existing accounts and formats 1–12 remain readable through explicit adapters; legacy restore rebuilds unverified derived snapshots. Modern Diary saves add an optional expected revision while earlier payload shapes remain supported. See [integrity and performance fixes](historical-season-integrity.md) for migration, recovery, and conflict behavior. The Habits and Constitution page responses retain their existing fields and add a `seasons` list; their optional `season` query selects a persisted Season owned by the profile.

Older phase documents describe the original locking behavior. This document supersedes those historical locking and frozen-rank rules.

## Automated verification

`HistoricalSeasonEditingTest` covers Habit and Diary reward propagation across a Season boundary, exact reward reversal, unrelated SP preservation, replay idempotency, stale Diary revisions, intermission gaps, historical calendar access, ownership, finalized Rank updates, and corrected-account export/restore using the existing archive format. Module regressions cover historical Numeric values, skips, violations, Objectives, Task reopening, and the preserved active-Season setup window. Existing portability regressions cover earlier archive shapes.

Run `php artisan test --compact`, `./vendor/bin/pint --test`, `npm run types:check`, `npm run lint`, `npm run build`, and `git diff --check`.

The initial historical-edit update passed 470 tests with 3,606 assertions. The integrity follow-up adds focused conflict, recovery, and semantic-archive coverage and is described in the [verification report](historical-season-integrity.md). PHP formatting, TypeScript, ESLint, the production asset build, and whitespace checks passed. All changed files remain under 500 lines. No database migrations or installed Docker instance changes were needed.

## Manual test checklist

- [ ] Select a completed Season on Seasons. Add or rename an Objective, toggle completion, and delete an Objective. Confirm the three-Objective limit, rebalanced SP, Rank, recap, and report agree after refreshing.
- [ ] Select an older Season on Habits. Toggle Boolean outcomes, skip/reset a day, edit/clear a Numeric value, and add/remove an eligible Flexible extra. Confirm persistence after reload.
- [ ] Correct a Habit day near a Season boundary that changes a streak multiplier. Confirm later outcomes, the current streak, and both Seasons' SP update; undo the correction and confirm exact reversal.
- [ ] Open an older Diary date. Edit content, mood, language, and mentions; wait for Saved, navigate away, and reopen it. Confirm streak rewards and later calendar/progress data update.
- [ ] Select an older Constitution Season. Record a violation, correct its date within that Season, and delete it. Confirm sequence numbers, penalty previews, and original-Season SP agree.
- [ ] Find a Task completed in an older Season. Mark it incomplete, confirm its original reward is removed, then edit it. Confirm a new completion rewards the current Season.
- [ ] During an intermission, correct a past Habit or Diary day and an Objective. Confirm no new Season starts and gap dates remain unavailable.
- [ ] Confirm future dates, dates before creation, archived lifecycle restrictions, and the active Season's Day 8 Objective setup lock still apply.
- [ ] Review the Season selectors and editing dialogs on desktop and mobile, with keyboard navigation and Light/Dark appearances.
- [ ] Export the corrected account and restore it into a separate test instance. Confirm historical records, SP, and Rank agree.

Browser-based manual checks remain pending; no Playwright or browser automation was used.
