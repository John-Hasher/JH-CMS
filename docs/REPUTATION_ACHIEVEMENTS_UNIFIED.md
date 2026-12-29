# Unified guide: user stats, reputation and achievements

One user action flows through three layers. Write the action once, in the stats layer; reputation and achievements read from it.

```
module code ──► UserStats::increment()/recordVote()   (user_stats counters)
                    ├─► Reputation::syncFromStats()    points per counted item (rules in staff panel)
                    └─► Achievement::queue()           evaluated at end of request
                                                       └─► badge earned ─► category reputation reward
```

| Layer | Class / table | Staff panel |
|---|---|---|
| Counters | `JH\User\UserStats`, `user_stats` | none (code only) |
| Reputation | `JH\User\Reputation`, `users.reps`, `reputation_log` | Community > Reputation (rules, levels, achievement rewards) |
| Achievements | `JH\User\Achievement`, `achievements`, `user_achievements` | Achievements, Task types |

Related, more detailed: [ACHIEVEMENTS_GUIDE.md](./ACHIEVEMENTS_GUIDE.md) (progress counters, events, direct grants).

## 1. What happens on each action

1. Module code calls `UserStats::increment($userId, 'comments')` (or `recordVote()` for votes) after saving the action.
2. `UserStats::apply()` updates `user_stats`. If the counter earns reputation, it calls `Reputation::syncFromStats()`.
3. `syncFromStats()` compares each counter with the log rows `stat:<rule>` (`ref_id` 1, 2, 3 ...) and adds one row per missing item, paying the rule's points. If the counter went down, it removes the newest rows and takes their points back.
4. `Achievement::queue($userId)` schedules `evaluateForUser()` for the end of the web request (off in CLI; set `Achievement::$autoEvaluate` to override).
5. Each newly earned badge pays its category's `reputation_points` once (`reputation_log` action `achievement`, `ref_id` = achievement id).

Rules for the reputation step:
- Points come from the staff panel rule (points, daily cap, enabled). A capped item is stored with 0 points and is not retried.
- Reputation never goes below 0.
- Rows from the old per-item system count as already paid, so nobody is paid twice.
- Never call `Reputation::award()` for an action that is already counted by a stat; it would pay twice.

## 2. Add a new counter and use it for points and achievements

Example: a new `quiz_wins` counter.

### 2.1 Database
Add a column in a new migration (`database/0NN_*.sql`), safe to re-run:

```sql
ALTER TABLE `user_stats` ADD COLUMN IF NOT EXISTS `quiz_wins` INT UNSIGNED NOT NULL DEFAULT 0;
```

`ADD COLUMN IF NOT EXISTS` works on MariaDB; on MySQL use the `information_schema` check used in `database/022_achievement_reputation.sql`.

### 2.2 Register the counter
In `UserStats::COLUMNS` add `'quiz_wins'`. Only listed columns can be written.

### 2.3 Count it in module code
Call once per real action, after it is saved. Wrap in try/catch: counting must never break the action.

```php
try {
    \JH\User\UserStats::increment($userId, 'quiz_wins');
    // undo: \JH\User\UserStats::increment($userId, 'quiz_wins', -1);
} catch (\Throwable $e) {
    (new \JH\Log())->error('reputation', 'Quiz tracking failed', ['error' => $e->getMessage()]);
}
```

A counter never goes below 0. Use a negative amount when the action is undone (deleted, revoked).

### 2.4 Give reputation points for it
1. `Reputation::RULES`: add `'quiz_win' => ['points' => 5, 'daily_cap' => 25]`. The key is lowercase letters, digits and `_`, max 40 characters (the log column is 40, and `stat:` is added in front, so keep it under 35).
2. `Reputation::STAT_RULES`: add `'quiz_win' => ['quiz_wins']`. Several counters can feed one rule (votes use both comment and forum counters).
3. `Reputation::BUILTIN_RULES`: add `'quiz_win'` so sites that saved their rules earlier still get it.
4. `Config::default_site_config()` (`reputation_rules`): add the same default.
5. `assets/lang/en/staff.php`: add `'reputation.action.quiz_win' => 'Winning a quiz'` (readable label in the staff panel).

The rule then appears in Staff Panel > Community > Reputation, where points, daily cap and enabled can be changed without code.

### 2.5 Use it for achievements
1. `Achievement::STAT_TASK_TYPES`: add `'quiz_wins' => ['quiz_wins', 'Win Quizzes', 'wins', '10']` (type key => column, name, unit, example target).
2. Run or write seed SQL (see `database/022_achievement_reputation.sql` for the pattern: `INSERT IGNORE` task types, tasks, then achievements guarded by `NOT EXISTS`), or create them by hand:
   - Staff Panel > Task types: the type appears automatically from `STAT_TASK_TYPES`.
   - Staff Panel > Achievements: add a task (type `quiz_wins`, target e.g. 10) and an achievement in a category (bronze, silver, ...) linked to it.
3. The reputation reward is the category's `reputation_points` (Staff Panel > Reputation > Achievement rewards, or the category form). No code needed.

## 3. Counters that are not plain increments

- **Votes:** use `UserStats::recordVote($ownerId, $voterId, $oldVote, $newVote, 'comment'|'forum', $db)`. Votes are -1, 0 or 1. It updates received and given counters and ignores self-votes. Call it only when the vote changed.
- **Total you can recompute:** use `Achievement::setProgress()` (see ACHIEVEMENTS_GUIDE.md section 3) for achievements only; reputation needs a `user_stats` counter.
- **Achievements without reputation per item:** use `Achievement::increment()` / `recordEvent()` with a `counter` / `event` task type. These do not touch `user_stats`, so they earn no per-item points, only the category reward.
- **One-off badge:** `Achievement::grantToUser($userId, 'Name')`. The category reward is paid only when the badge is awarded through `evaluateForUser()`; for a direct grant call `Reputation::award($userId, 'achievement', $achievementId, $points)` yourself (once per achievement id).

## 4. Manual points (rare)

```php
Reputation::award($userId, 'my_action', $refId);            // uses the staff rule, once per ($user, action, ref)
Reputation::award($userId, 'achievement', $achId, 50);     // fixed points, no rule, no cap
Reputation::removePoints($userId, $moderatorId, 10, 'reason');
```

`award()` opens its own transaction: do not call it inside another transaction on the same connection (the DB connection is a single PDO). Prefer counters, which are paid by `syncFromStats()`.

## 5. Checklist for a new activity

- [ ] Column in `user_stats` (migration) and entry in `UserStats::COLUMNS`
- [ ] `UserStats::increment()` after the action (and `-1` when it is undone), inside try/catch
- [ ] Reputation: `RULES`, `STAT_RULES`, `BUILTIN_RULES`, config default, `reputation.action.*` label
- [ ] Achievements: `STAT_TASK_TYPES` entry, tasks and achievements seeded or created in the staff panel
- [ ] Category reward points set in the staff panel
- [ ] Test with a fake `Dbexec` (see `backend/tests/user_stats.php`)
- [ ] Final message lists every SQL file the site owner must run

## 6. Troubleshooting

- **No points after an action:** check the rule is enabled in the staff panel, the counter is listed in `UserStats::COLUMNS`, and `logs` for the `reputation` channel (failures are logged there).
- **Points given once but not for later actions:** the daily cap may be reached (the item is stored with 0 points).
- **Badge not granted:** achievements are evaluated at the end of the web request; check the task's target and that the task and achievement are enabled.
- **Reward not paid:** `achievement_categories.reputation_points` must be above 0 (run `database/022_achievement_reputation.sql`).
