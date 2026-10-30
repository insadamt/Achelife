This report explains the historical-edit integrity fixes, their compatibility policy, and their verification checklist. It depends on the module progression engines, source-total reconciliation, revision-confirmed Diary saves, and versioned account portability.

# Historical Season integrity and performance

## Fixed issues

1. **Silent Diary conflicts:** modern autosaves send an optional `expected_revision` in addition to the existing client revision. A stale expected revision returns HTTP 409 with the current revision and saved text. The editor keeps its draft, pauses autosave, and offers review plus explicit replacement. Local writes are serialized and Saved is shown only after acknowledgement of the submitted revision. Previous payload shapes retain their original revision-ordering behavior.
2. **Intermission Habit history:** synchronization resolves elapsed required dates through the latest persisted Season's end, including missing final days and Pending outcomes. It never creates gap occurrences or starts another Season.
3. **Historical Objective attribution:** nullable `objectives.completed_on` records the effective activity date separately from the actual `completed_at` timestamp. Historical completion defaults to the original Season's last day. Old null dates use a bounded timezone-aware fallback, so trajectories include their rewards.
4. **Numeric precision:** accepted Numeric values are rounded to three decimals using decimal arithmetic before comparison and persistence. For example, `0.9999` becomes `1.000` and reaches a target of `1.000`. The editor uses canonical ungrouped values rather than locale-formatted number strings.
5. **Season total drift:** affected Seasons reconcile their signed balance from real Task, Habit, Diary, active Objective, and Constitution contributions within the edit transaction. Unsupported balance offsets are no longer preserved as if they were another module's reward.
6. **Archive snapshot trust:** new format-13 exports verify reward, streak, penalty, completion, effective-date, and finalized-Rank semantics in addition to checksums, ownership, relationships, and sum equality. A 999-SP reward with matching totals is rejected when its rule snapshots imply 4 SP.
7. **Stale finalized Rank:** reconciliation refreshes Rank even if SP does not change. Ordinary finalization also compares supported keys with the stored balance instead of accepting any supported key blindly.
8. **Unnecessary replay and writes:** Diary text/mood/language edits that keep completion unchanged skip progression replay. Habit and Diary propagation stops after an unchanged Season streak boundary. Changed snapshots are written in batches, and Habit current streak is persisted once after replay.

## Source-of-truth and transaction boundary

Recorded activities, original rule snapshots, and effective dates determine derived rewards. After replay, each affected Season must satisfy:

`season_points = Task rewards + Habit rewards + Diary rewards + active Objective rewards + Constitution penalties`

Finalized Rank must match that balance. Source edits, derived snapshots, totals, and Rank commit together or roll back. Monetary records remain independent of progression.

Stopping at an unchanged Season boundary is valid when later inputs and snapshots are already consistent. The full-account audit/rebuild path intentionally ignores that shortcut to diagnose and repair older inconsistent snapshots.

## Upgrade and archive compatibility

Migration `2026_10_30_000000_add_objective_effective_completion_date.php` adds only a nullable date column. Existing records, IDs, timestamps, and archive inputs are retained; old Objective dates remain readable without an immediate data rewrite.

New exports use archive format 13. Formats 1–12 retain their explicit readers and earlier row shapes, including Objective rows without `completed_on`. Legacy restore preserves source inputs and rebuilds their unverified derived values after normal bounded catch-up, inside the restore transaction. It does not fabricate intermediate Seasons. Format-13 archives must already satisfy the stricter semantic contract.

This change is prepared for internal RC verification. No release was published, no installed Docker instance was modified, and the migration has only been exercised in isolated test databases.

## Existing-account audit and repair

The following commands operate on the selected database connection. The default audit computes differences in a transaction and rolls them back; it does not persist repairs.

```bash
php artisan achelife:progression --json
php artisan achelife:progression --repair --json
```

The report lists changed row counts by table. `--repair` explicitly commits the rebuilt derived state. The command shares the account-operation lock with requests and restores. `--user=ID` is available for explicit profile selection. The rebuild includes archived/deleted Habit history, Diary content-derived state, original Task completion snapshots, Objective distributions and dates, Constitution sequences, balances, and finalized Ranks. Repeating a successful repair should produce a consistent audit with zero differences.

No audit or repair was run against live account data during implementation.

## Automated verification

The final PHP suite passed **484 tests with 3,681 assertions**. PHP formatting, TypeScript, ESLint, the production asset build, whitespace checks, and the 500-line file limit passed. Coverage includes revision conflicts, first-entry races, pending and missing intermission final days, Objective date fallback, Numeric rounding, SP/Rank repair, non-persistent audit, explicit repeatable repair, transactional rollback, legacy formats 1–12, and rejection of inconsistent new-format snapshots.

## Performance verification

File-backed SQLite on the same local NVMe/ext4 machine, one warm-up and three measured runs per case. Values are median backend action times for a 10,000-row dependent history, including the edited record. Setup, validation, HTTP/browser/network time, and Diary debounce are excluded.

| Scenario | Before | After |
| --- | ---: | ---: |
| Habit, entire streak changes | 3.519 s | 1.602 s |
| Diary, entire streak changes | 3.898 s | 1.795 s |
| Habit, effect ends after seven rows | 1.375 s | 0.137 s |
| Diary, effect ends after seven rows | 1.641 s | 0.064 s |
| Diary text only, completion unchanged | 2.111 s | 0.059 s |

The rerun passed 454,739 assertions covering every fixture's streaks, rewards, source totals, finalized Ranks, and Habit current streak. Query count for the 10,000-row Diary text-only case fell from 1,014 to 18. The external harness compares row fingerprints outside the timer after batch writes; the baseline used per-model update events. Shared hardware variance and this measurement difference make these indicative comparisons, not deployment latency guarantees.

## Manual verification checklist

- [ ] Apply the migration through the normal internal RC upgrade workflow on an isolated instance and confirm old Objectives still render.
- [ ] Open the same Diary date in two editors. Save different drafts; verify an explicit conflict, preserved local text, saved-version review, and deliberate resolution.
- [ ] Type while an autosave is in flight; verify later input is acknowledged accurately and navigation waits for it.
- [ ] Leave a final required Habit day Pending, enter intermission, and correct an earlier day. Confirm final Missed resolution, correct streak, and no gap rows.
- [ ] Complete and undo a historical Objective. Confirm actual edit timestamp, effective original-Season date, trajectory, SP, and Rank agree.
- [ ] Test Numeric rounding around a target, including `0.9999`, and reopen values above 999 in different locales.
- [ ] Correct Habit/Diary history across multiple Seasons; confirm later rewards and exact undo, including when a missed day stops propagation.
- [ ] On disposable inconsistent fixtures, run the default audit, verify no persisted changes, run explicit repair, and verify the next audit reports zero differences.
- [ ] Restore representative formats 1 and 12, re-export as 13, and verify source data plus repaired derived values. Confirm malformed new-format snapshots fail before replacement.
- [ ] Measure full UI latency and another request during a long edit on deployment-like hardware; confirm save/error indicators retain drafts.

Browser checks remain pending. No Playwright or browser automation was used.

## Suggested commits

- `fix: reconcile historical progression and protect conflicting diary saves`
- `perf: bound historical replay and batch derived snapshot writes`
- `feat: add progression audit and versioned archive verification`
