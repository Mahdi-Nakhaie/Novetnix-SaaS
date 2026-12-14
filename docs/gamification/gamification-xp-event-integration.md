# Gamification — XP Event Integration (implemented)

Task 03 deliverable. How a verified fact becomes an XP award, where the
transaction boundary sits, and what happens when something fails.

Labels: **VERIFIED** · **IMPLEMENTED** · **NOT IMPLEMENTED** · **NOT TESTED** ·
**BLOCKED**.

---

## 1. The chain

```
trusted module          task 02 engine              task 03 domain
──────────────          ───────────────             ───────────────
verified write    ──▶    gamification_events   ──▶   xp_event_handler()
   commits              (deduplicated)              │
                                                     ├─ rule lookup
                                                     ├─ xp_transactions row
                                                     ├─ xp_level_history row
                                                     └─ audit
```

The engine is not modified. Task 03 adds one registered handler and one emitter
per producing module.

---

## 2. Handler registration

`src/app.php`, after the engine is loaded:

```php
require_once __DIR__.'/xp.php';
xp_register_handlers();
```

`xp_register_handlers()` calls `gamification_handler_register()` — the explicit
registry from task 02 — for each event type in `XP_HANDLED_EVENT_SOURCES`. The
registry refuses an undeclared type, so this list can never name something the
engine does not know, and nothing is loaded from a request string.

Registered types: `learning.lesson_completed`, `learning.quiz_passed`,
`learning.course_completed`, `challenge.passed`, `dataset.imported`,
`darycheh.completed`, `community.post_published`, `community.reply_published`,
`project.completed` (registered, always refused — see §5).

---

## 3. Emitters

Each emitter runs **after** the module's own write has committed, and only at a
verified transition.

| Module | Site | Event | Condition |
| --- | --- | --- | --- |
| `src/app.php` | lesson quiz submit | `learning.lesson_completed` | `verified_lesson_completion()` is true |
| `src/app.php` | lesson quiz submit | `learning.course_completed` | `course_lessons_complete()` is true |
| `src/exam.php` | `exam_finalize()` | `learning.quiz_passed` | attempt submitted and passed |
| `src/exam.php` | `exam_finalize()` | `learning.lesson_completed`, `learning.course_completed` | same pass |
| `src/learning_projects.php` | `lp_grant()` | `project.completed`, `challenge.passed` | assessment passed, versions match, every check green |
| `src/datasets.php` | import loop | `dataset.imported` | last file written and state `succeeded` |
| `src/darycheh.php` | scenario action | `darycheh.completed` | attempt reached `completed` |
| `src/community_compose.php` | `community_post_create()` | `community.post_published` | post inserted as published |
| `src/community_post.php` | `community_comment_add()` | `community.reply_published` | reply to another member's post |

Every call goes through `gamification_emit_safe()`, which:

- returns immediately if a transaction is still open, so an event never
  describes an uncommitted fact;
- catches any failure, logs the event type and the error class (never the
  payload), and lets the learner's action succeed.

The trade-off is explicit: a broken engine must not break learning. The cost is
that an event can be missing, and the diagnostics
(`tools/gamification_events.php failures`) are how that is found.

---

## 4. Transaction boundary

Task 02 established it, and task 03 keeps it exactly:

```
BEGIN                              ← the engine's processing transaction
  UPDATE gamification_events …     ← claim
  xp_event_handler($event)         ← handler runs here
    INSERT xp_transactions …       ← the award
    INSERT xp_level_history …      ← the transition
  UPDATE gamification_events …     ← terminal status
COMMIT
```

Consequences, each asserted by the suite:

- A processed event cannot exist without its XP row.
- An XP row cannot exist without a processed event that caused it (the handler
  only runs inside the processing transaction).
- A handler failure rolls back the award and the level history, and the failure
  is then recorded in a second transaction so the failure itself is not lost.
- A failure never deletes the event: the fact happened, only its reward did not.

The event row and the learner's original action are **not** in one transaction —
the action commits first, by design, because the event must describe something
that already exists.

---

## 5. Why `project.completed` is refused

`lp_grant()` already writes `project_completions` **and** the XP ledger row in
one transaction. That was true before this task and remains true.

If the XP handler also paid for `project.completed`, a single completion would
produce two ledger rows. The ledger's `UNIQUE(event_id)` would refuse the second
— but relying on a constraint to catch a wrong design is not a design. So the
handler checks `XP_LEGACY_DIRECT_SOURCES` first and returns
`skip: legacy_source`.

The event is still recorded, so a future module can react to a project
completion without paying XP for it twice.

---

## 6. Duplicate protection, layer by layer

| Layer | Guard | What it stops |
| --- | --- | --- |
| Module | `project_completions` PK, `lesson_progress` upsert | the same action writing twice |
| Emitter | `gamification_emit_safe` after commit only | an event for an uncommitted fact |
| Engine | `UNIQUE(idempotency_key)`, `UNIQUE(source_module, source_entity_type, source_event_id)` | a repeated delivery creating a second event |
| Engine | conditional `UPDATE … WHERE status='pending'` | two processes processing one event |
| Domain | `UNIQUE(user_id, source, source_key)` | the same fact paying twice |
| Domain | `UNIQUE(event_id) WHERE event_id IS NOT NULL` | a second integration paying for the same event |
| Domain | `UNIQUE(user_id, level)` on level history | a level-up recorded twice |

Each layer is verified independently in `tools/tests/tests-xp.php`.

---

## 7. Idempotency of the source identity

The engine's natural key is `(source_module, source_entity_type,
source_event_id)` — **not** scoped to the user. Every emitter therefore puts the
learner in the id:

| Event | `source_event_id` |
| --- | --- |
| lesson completed | `lesson:<lesson_id>:user:<user_id>` |
| quiz passed | `attempt:<attempt_id>` (an attempt already belongs to one learner) |
| course completed | `course:<course_id>:user:<user_id>` |
| project completed | `project:<project_id>:run:<run_id>` |
| challenge passed | `challenge:<learning_key>:user:<user_id>` |
| dataset imported | `import:<import_id>` |
| darycheh completed | `attempt:<attempt_id>` |
| community post | `post:<post_id>` |
| community reply | `reply:<reply_id>` |

The suite asserts that a source id reused for a second learner is a duplicate —
which is why the emitters include the learner where the underlying id does not.

---

## 8. Failure behaviour

| Situation | Result |
| --- | --- |
| No handler for the type | event `skipped`, `no_handler` |
| Handler, but master switch off | event `skipped`, `ineligible` (`rules_disabled`) |
| Handler, no active rule | event `skipped`, `ineligible` (`no_active_rule`) |
| Daily cap reached | event `skipped`, `ineligible` (`daily_cap`) |
| Ledger already holds the award | handler returns `skip: already_awarded`; event `skipped` |
| Handler throws | award rolled back, event `failed`, retryable per task 02 |
| Emitter throws | logged; learner action unaffected; no event |

None of these is silent: every one lands in `gamification_audit_logs` and is
readable from `tools/gamification_events.php failures`.

---

## 9. Replaying history

The brief forbids replaying historical skipped events without an approved
policy, and nothing in this task does. Events recorded before task 03 that were
`skipped / no_handler` stay that way. A backfill, if ever approved, would be a
separate operation with its own audit trail — the event table's unique keys make
it safe to attempt, but it is not attempted here.
