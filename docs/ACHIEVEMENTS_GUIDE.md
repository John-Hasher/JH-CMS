# Achievements: Task Progress, Events and Reputation

Classes: `JH\User\Achievement`, `JH\User\Reputation`. For the full flow (user stats, reputation points and achievements together) see [REPUTATION_ACHIEVEMENTS_UNIFIED.md](./REPUTATION_ACHIEVEMENTS_UNIFIED.md).

## 1. Concepts

| Item | Table | Purpose |
|---|---|---|
| Task type | `achievement_task_types` | Defines a metric (`type_key`, unit, tracking mode). |
| Task | `achievement_tasks` | A rule: task type + target value (e.g. `lottery_tickets` >= 100). |
| Achievement | `achievements` | Badge (category + name) linked to one task. |
| Progress counter | `user_task_progress` | One row per (`user_id`, `task_type`) holding `current_value`. |
| Event log | `achievement_events` | One row per (`user_id`, `event_key`, `reference_id`). |
| Earned badge | `user_achievements` | Ledger of awarded achievements. |

Tracking modes of a task type:
- `counter`: value read from `user_task_progress`.
- `event`: value = number of `achievement_events` rows where `event_key` = task type key.
- `builtin` / `date`: computed from tracker tables / date, no module code needed.

Awarding: achievements are awarded by `Achievement::evaluateForUser($userId)`, which runs when the user views their profile. `track()`, `increment()` and `recordEvent()` only store progress; they do not award the badge themselves.

## 2. Adding a new tracked task end to end

1. Staff Panel, Task Types (`/staffpanel/task-types/`): add a type, e.g. `type_key = lottery_tickets`, unit `tickets`, mode `counter` (or `event`).
2. Staff Panel, Achievements: add a Task using that type with a target (e.g. `100`).
3. Add an Achievement (category + name + description) linked to the task.
4. Call the API from your module code (section 3).

`type_key` in code must match the Task Type key exactly.

## 3. Progress API (`user_task_progress`)

```php
use JH\User\Achievement;

// +1 (returns the new total)
Achievement::increment($userId, 'lottery_tickets');

// +N, optionally storing the last reference id (stored in last_reference_id)
Achievement::increment($userId, 'bonus_spent', 500, $orderId);

// Same as above, explicit form: track($user, $type, $amount, $incremental, $ref)
Achievement::track($userId, 'bonus_spent', 500, true, $orderId);

// Absolute value (overwrites), e.g. recomputed totals
Achievement::setProgress($userId, 'badges_collected', 10);
```

Notes:
- Use `counter` mode task types for these calls.
- `increment` is not idempotent. Call it once per real action, inside the same transaction/flow that saves the action.
- Use `setProgress` when you can recompute the total (safe to repeat).

## 4. Event API (`achievement_events`)

```php
// true when newly recorded, false if (user, event_key, reference_id) already exists
Achievement::recordEvent($userId, 'quest_finished', $questId);
```

Notes:
- Use `event` mode task types. `event_key` must equal the task type key.
- `$referenceId` must be > 0. It makes the call idempotent, so the same item cannot be counted twice (a quest id, order id, torrent id ...).
- Progress = count of distinct reference ids for that user and key.
- `special_date_login` types log their own events (`login_date_MM-DD`); do not record them manually.

## 5. Direct grant / revoke

```php
Achievement::grantToUser($userId, 'Special Supporter'); // by exact name or id; true if newly granted
Achievement::revokeFromUser($userId, 5);                // true if a badge was removed
```

Use for manual or one-off awards that do not fit a task.

## 6. Using achievements and reputation together

### 6.1 Reputation drives achievements (already supported)

Reputation awards update `users.reps`. The built-in task type `reputation_points` reads `users.reps`, so:

1. Create a Task: type `reputation_points`, target `500`.
2. Create an Achievement linked to it (e.g. "Veteran Contributor").

No extra code is needed: any `Reputation::award()` raises `reps`, and the badge is awarded on the next profile evaluation.

### 6.2 One action feeding both systems

Call both from the same place so a single action gives reputation and progress:

```php
use JH\User\Achievement;
use JH\User\Reputation;

// after a comment is saved
Reputation::award($userId, 'comment', $commentId);   // points, daily cap, once per item
Achievement::recordEvent($userId, 'comment_posted', $commentId); // event task type
```

Pick the system by need:
- Reputation: ongoing score with caps/levels (rules in Staff Panel, Reputation).
- Achievement: milestone badge at a target.
- Builtin types (`comment_count`, `torrent_uploads`, `forum_topics`, `forum_replies`, `post_likes`) already count from the tracker tables; do not duplicate them with events.

### 6.3 Achievement grants reputation (built in)

`evaluateForUser()` now awards the category's `reputation_points` (set in the staff panel category form) after each newly earned badge, once per badge (action `achievement`). Evaluation also runs at the end of any request that tracks an action. The manual pattern below applies only to direct grants.

Reputation actions come from `Reputation::RULES` / the `reputation_rules` site config, and `award()` is once per (`user_id`, `action`, `ref_id`). To give a bonus when a badge is earned, add a rule, e.g. `achievement_bonus => points 25` (no `daily_cap`), then after a successful grant:

```php
if (Achievement::grantToUser($userId, $achievementId)) {   // true only on first grant
    Reputation::award($userId, 'achievement_bonus', $achievementId);
}
```

Using the achievement id as `ref_id` guarantees the bonus is given once per badge. This works for direct grants. For badges awarded automatically in `evaluateForUser()`, the same two lines would need to be added where it inserts into `user_achievements`.

Avoid loops: do not give the bonus for a badge whose task is `reputation_points`, or a bonus can push the user over the next reputation target in a chain (acceptable if intended, but plan the targets).

### 6.4 Revoking

- `Reputation::revoke($userId, 'comment', $commentId)` lowers `reps` but does not remove badges already earned.
- Remove a badge manually with `Achievement::revokeFromUser()`.

## 7. Checklist

- [ ] Task type key in code == `type_key` in Staff Panel.
- [ ] Mode matches the call (`counter` for `increment`/`setProgress`, `event` for `recordEvent`).
- [ ] Task and achievement are enabled (and their category).
- [ ] Reference ids are real, positive, unique per action.
- [ ] Badge appears after the user's next profile view (evaluation point).
