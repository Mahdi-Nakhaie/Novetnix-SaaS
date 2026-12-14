# Gamification — XP Reward Rules (implemented)

Task 03 deliverable. Where an amount comes from, what is approved, and why the
rules ship inactive.

Labels: **VERIFIED** · **IMPLEMENTED** · **NOT IMPLEMENTED** · **NOT TESTED** ·
**BLOCKED**.

---

## 1. The rule table

`reward_rules`:

| Column | Meaning |
| --- | --- |
| `event_type` | the event the rule pays for |
| `variant_key` | a sub-case (empty today; kept so a later module can add one without a new table) |
| `xp_amount` | what the rule pays, `>= 0` |
| `active` | only an active rule is ever applied |
| `rule_version` | increments on every edit; a ledger row names the version it used |
| `daily_cap` | optional ceiling per learner per day |
| `conditions_json` | reserved for eligibility conditions; validated JSON |
| `effective_from`, `note` | when and why |

Two constraints make the table safe:

- `UNIQUE(event_type, variant_key, rule_version)` — a version is written once;
- a **partial unique index** on `(event_type, variant_key) WHERE active = 1` —
  at most one active rule per event type, enforced by the database rather than
  by whoever writes it.

Changing a value means inserting a new version and deactivating the old one, so
history keeps its original amounts. `tools/gamification_xp.php rule-set` does
exactly that inside one transaction and writes an audit row.

---

## 2. The master switch

`gamification_config.xp_rules_enabled` is `0`.

While it is off, `xp_event_handler()` answers `skip: rules_disabled` before it
looks at any rule. That is the state the product is in, because **no per-event
value has been approved** (open decision D-02).

The brief is explicit about this: complete the infrastructure, keep unapproved
rules inactive, and do not deploy active reward rules whose values have not been
approved. So the pipeline is live and honest — events are recorded, the handler
runs, and nothing is paid.

---

## 3. Event mapping

| Event type | Source module | Ledger source | Eligibility (as implemented) | Repeatability | Duplicate guard |
| --- | --- | --- | --- | --- | --- |
| `learning.lesson_completed` | `learning` | `lesson` | lesson verified by the published quiz hash | once per lesson | `(user,lesson,lesson:<id>)` + `event_id` |
| `learning.quiz_passed` | `quiz` | `quiz` | attempt submitted and `passed = 1` | once per attempt | `(user,quiz,attempt:<id>)` + `event_id` |
| `learning.course_completed` | `course` | `course` | every published lesson verified | once per course | `(user,course,course:<id>)` + `event_id` |
| `challenge.passed` | `project` | `challenge` | assessment passed with a matching version and every check green | once per challenge | `(user,challenge,challenge:<key>)` + `event_id` |
| `dataset.imported` | `dataset` | `dataset` | import reached `succeeded` | once per import | `(user,dataset,import:<id>)` + `event_id` |
| `darycheh.completed` | `darycheh` | `darycheh` | attempt reached `completed` | once per attempt | `(user,darycheh,attempt:<id>)` + `event_id` |
| `community.post_published` | `community` | `community` | post published, not deleted | daily cap available | `(user,community,post:<id>)` + `event_id` |
| `community.reply_published` | `community` | `community` | reply to **another member's** post | daily cap available | `(user,community,reply:<id>)` + `event_id` |
| `project.completed` | `project` | — | **refused**: the module already paid | — | `skip: legacy_source` |

Events that are **not** rewarded, and why:

| Event | Why not |
| --- | --- |
| `learning.lesson_started` | opening a page is not an achievement |
| `project.created` | creating an empty project is not learning |
| `workspace.run_succeeded` | running code is practice; the graded completion pays |
| `darycheh.started` | starting is not finishing |
| `community.post_hidden` | a moderation action, not a learner achievement |
| `subscription.*` | commerce never pays XP |
| `user.registered`, `user.verified` | account existence, not learning |
| `learning.lesson_reopened` | a reversal signal, not an award |

---

## 4. How a rule is applied

```php
xp_event_handler(array $event): array
```

1. The event type must be one the XP domain handles.
2. A legacy direct payer is refused, so nothing is paid twice.
3. The master switch must be on.
4. An active rule must exist with a positive amount.
5. The daily cap, if set, is checked against **today's ledger rows for that
   rule** — the ledger is the counter, so a cap cannot drift.
6. The award is written with `event_id`, `rule_id`, `rule_version` and
   `formula_version`.
7. The level transition is recorded.
8. An `xp_awarded` activity row is written for the existing analytics.

Every refusal returns `['skip' => reason]`, which the engine records as
`skipped / ineligible`. A refusal is visible in
`tools/gamification_events.php failures`, never silent.

---

## 5. Proposing values (not approving them)

No value is approved. The following is a **proposal for D-02**, not a
configuration that ships:

| Event | Proposed XP | Rationale |
| --- | --- | --- |
| lesson completed | 20 | smaller than a project; a course is many lessons |
| quiz passed | 10 | first pass only; the lesson award is the main one |
| course completed | 150 | the unit of finished learning |
| challenge passed | 0 | already paid by the catalogue's own `xp` value |
| dataset imported | 15 | first import per project |
| darycheh completed | 40 | a full scenario; less than a graded project |
| community post | 10 | capped at 30/day |
| community reply | 5 | capped at 30/day |

Two rules of thumb behind it: a project stays the most valuable single action
(60–260 XP in the catalogue), and a day of ordinary learning should not exceed
roughly one early level (500 XP).

Activating any of this requires an explicit approval, then:

```
php tools/gamification_xp.php rule-set learning.lesson_completed --amount=20 --activate
php tools/gamification_xp.php switch on
```

---

## 6. Why nothing pays today

`reward_rules` is empty and the switch is off. Consequences, stated plainly:

- **No XP is generated** by lessons, quizzes, courses, challenges, datasets,
  darycheh or community in this release.
- The two existing sources keep working unchanged: a project completion and an
  achievement claim still write their ledger row through
  `learner_xp_award()` → `xp_ledger_award()`.
- The definition-of-done item "reward values are centrally controlled and
  approved" is satisfied by the mechanism; "rewards are generated from approved
  events" is **BLOCKED** on D-02 for the new sources, and is reported as such
  rather than worked around.
