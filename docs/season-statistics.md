This file defines Season analysis and comparisons, derived from the same authoritative records used by closeout and progression.

# Season stats

Season stats are available from the selected Season on `/seasons`. The Season selector includes **Overview** and **Stats** views so Rank, the 30-day pulse, and Objectives remain separate from performance analysis.

The Stats view loads on demand. Selecting it does not add statistics queries to the initial Seasons response, including when a user has a long Season history.

## Definitions

- Season SP is the authoritative signed `season_points` balance.
- SP today is the net Task, Habit, Diary, Objective, and Constitution SP attributed to the latest displayed Season day.
- Daily average divides the authoritative Season SP by elapsed Season days.
- The SP trajectory attributes completed Tasks in the user's saved timezone. Objectives use their stored effective completion date, with a bounded timezone-aware fallback for older rows. Habit, Diary, and Constitution activity uses its stored local calendar date. Its **Cumulative** view shows the running Season balance, while **Daily SP** shows the net SP attributed to each individual day. Both views preserve negative SP.
- The trajectory follows the Task statistics chart pattern: every displayed day is keyboard-focusable and reveals its daily SP change and cumulative total on hover or focus.
- The comparison line uses the nearest earlier finalized Season. The displayed delta compares the same elapsed day, while a completed Season compares Day 30.
- SP sources and practical outcomes reuse the same authoritative derived summary as Season closeout. No statistics snapshot or duplicated JSON is stored.

Current Seasons call the view **Season performance**. Completed Seasons call it **Season report**. The report is a read-only view of the latest records; [historical corrections](historical-season-editing.md) update its outcomes, SP, Rank, and comparisons.

Season stats and closeout comparisons use the shared `signed change | signed percentage change` pill. The Stats view compares the matched day of the previous Season. A zero baseline shows `—` for the undefined percentage change; equal values show `0 | 0%`.
