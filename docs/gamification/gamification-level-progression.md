# Gamification — Level Progression (implemented)

Task 03 deliverable. The curve, why it was chosen, and how a total becomes a
level.

Labels: **VERIFIED** · **IMPLEMENTED** · **NOT IMPLEMENTED** · **NOT TESTED** ·
**BLOCKED**.

---

## 1. The problem

The shipped curve was a nine-entry table in `src/skill_profile.php`:

```
500, 1200, 2200, 3400, 5000, 7000, 9500, 12500, 16000
```

Level 10 at 16000 XP was the end of the line. The brief requires unlimited
levels without changing what existing learners see.

Open decision D-01 offers five families: fixed table, linear, quadratic,
exponential, hybrid. It is still **REQUIRES APPROVAL**, so no new constants were
invented.

---

## 2. What was implemented

**Version 1: `legacy_continuation`.**

- Levels 1–10 use the shipped thresholds **verbatim**. Every existing learner's
  level is therefore unchanged — the suite asserts all nineteen boundary cases
  against the old table.
- Past level 10 the curve continues with the same arithmetic the table already
  uses at its end: the last gap is **3500**, and the last growth of the gap is
  **500**, so each new level costs 500 more than the one before.

```
gap(n)   = 3500 + 500·(n − 10)        for n ≥ 10
L(n)     = 16000 + 3500·m + 250·m(m−1),  m = n − 10
```

| Level | Starts at XP |
| --- | --- |
| 10 | 16 000 |
| 11 | 19 500 |
| 12 | 23 500 |
| 13 | 28 000 |
| 20 | 100 000 |

Nothing here is an invented constant: 16000, 3500 and 500 all come from the
table that is live today. The model name and its version live in
`gamification_config` (`level_model`, `level_model_version`), so a later
balancing decision is a configuration change with a new version number, not a
code change.

### 2.1 Why not quadratic or exponential

The brief lists them, but choosing one now would be choosing unapproved
constants. The shipped table is not a clean quadratic — its gaps are
500, 700, 1000, 1200, 1600, 2000, 2500, 3000, 3500 — so any fitted curve would
change some existing learner's level. A continuation preserves every level and
still removes the ceiling. If D-01 later approves a different family, it is a
new `level_model_version`, and the ledger's `formula_version` column keeps old
awards explainable.

---

## 3. Computing a level

`xp_level_for(int $xp): array` returns:

```php
['level'=>…, 'xp'=>…, 'floor'=>…, 'next'=>…, 'remaining'=>…, 'progress'=>…, 'formula_version'=>…]
```

- Below 16000: a scan of nine entries — the same work the product always did.
- At or above 16000: a **binary search** over the closed form, so level 9000
  costs the same ~30 steps as level 12. The curve is never walked level by
  level.
- All arithmetic is integer. `intdiv()` is used for the quadratic term and for
  the percentage; no float ever decides a level.
- `XP_CURVE_MAX_LEVEL = 1_000_000` is not a product cap. It is where the closed
  form would stop fitting a 64-bit integer; the suite checks totals up to 10¹⁰
  land on a level whose threshold is below them and whose next threshold is
  above.

`skill_level()` keeps its old signature and keys, now delegating to
`xp_level_for()`. Its `next` is never null any more, so the "highest level"
branch in the progress page is unreachable — it is left in place rather than
deleted, because deleting it is unrelated cleanup.

---

## 4. Multiple level-ups in one award

`xp_level_history_record($userId, $xpBefore, $xpAfter, $eventId)`:

- computes the level before and after;
- writes **one row per level crossed**, in order, each carrying the same
  `xp_before` / `xp_after` pair and the event that caused it;
- a single award that crosses nine levels writes nine rows.

The table's `UNIQUE(user_id, level)` is the guarantee that a level is recorded
**once, ever**. A replayed award, a retry, a duplicate integration or a second
call all find the level already there and write nothing — verified by the suite.

A level-up therefore cannot be "triggered repeatedly when the same XP
transaction is processed again", which is the brief's explicit requirement.

---

## 5. History

`GET /gamification/summary` returns the last ten transitions. Each row carries
`level`, `xp_before`, `xp_after`, `event_id`, `formula_version` and
`created_at`, so a reader can see when a level was reached and by which award,
and under which formula.

Level history is **not** a second XP ledger: it records transitions, not
amounts. The amounts live in `xp_transactions`, which remains the only source of
a total.

---

## 6. What is not implemented

- **No level-up reward.** No NEXA, badge, avatar item or shop credit is granted
  on level-up. The brief forbids it in this task.
- **No level-up event.** A future module that wants to react to a level-up has
  the history table to read. Emitting an event from inside a handler would
  re-enter the engine, which the brief forbids without an approved
  non-recursive mechanism; so the contract is "read `xp_level_history`", and
  that is documented rather than worked around.
- **No recalculation of history.** A future formula change does not rewrite old
  rows. `formula_version` on each row is what keeps them explainable.

---

## 7. Cost

Measured with `outputs/bench/xp_bench.php` on the production host:

| Call | Average |
| --- | --- |
| `xp_level_for()` at a low total | 7 µs |
| `xp_level_for()` at 10⁸ XP | 4 µs |
| `xp_level_threshold()` | under 1 µs |

A high total is not slower than a low one: the binary search over the closed
form takes the same ~20 steps regardless of the level, and the closed form is
integer multiplication. There is no loop over the levels a learner has passed.

---

## 8. Verification

`tools/tests/tests-xp.php`, sections C and D:

- every shipped threshold maps to its old level (19 boundary cases);
- one XP below, exactly at, and one XP above the new thresholds;
- 400 consecutive levels are strictly increasing;
- level 5000 is reachable and correct;
- totals of 10⁶, 10⁸ and 10¹⁰ land on the right level without overflow;
- a single award crossing nine levels records nine transitions;
- replaying that award records none.
