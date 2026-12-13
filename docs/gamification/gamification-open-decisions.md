# Gamification — Open Product Decisions

Task 01 deliverable. Every item below is **REQUIRES APPROVAL**. Nothing here is
implemented, and no default is silently applied. Where a recommendation is
given, it is a technical recommendation, not a product decision.

Labels: **VERIFIED** · **PROPOSED** · **UNKNOWN** · **REQUIRES APPROVAL**.

---

## D-01 — XP progression curve (unlimited levels)

The brief requires unlimited levels but does not approve a formula. The current
code uses nine fixed thresholds, so level 10 is the maximum today (VERIFIED
`SKILL_LEVELS` in `src/skill_profile.php`).

Let `L(n)` be the cumulative XP required to reach level `n` (`L(1)=0`).

### Option A — Fixed table (current)

`L = [0,500,1200,2200,3400,5000,7000,9500,12500,16000]`, then stop.

- **Pros:** trivially predictable; easy to balance by editing ten numbers;
  already shipped and tested.
- **Cons:** not unlimited; every new level is a manual edit; late-game pacing is
  arbitrary.

### Option B — Linear

`L(n) = a·(n−1)`

- **Pros:** simplest; every level costs the same; easy to explain.
- **Cons:** feels flat; early levels are slow relative to later progress;
  rewards do not feel like acceleration.

### Option C — Quadratic (recommended shape)

`L(n) = round(a·(n−1)² + b·(n−1))`

- **Pros:** smooth, unlimited, matches the current table's shape closely
  (differences between thresholds grow); two parameters are enough to balance;
  closed-form inverse for “level from XP” is cheap.
- **Cons:** late levels become long; needs a cap on per-event XP or the curve
  loses meaning; a player who joins late perceives a steep wall.

### Option D — Exponential

`L(n) = round(a·(r^(n−1) − 1))`, `r > 1`

- **Pros:** strong long-tail prestige; top levels are genuinely rare.
- **Cons:** very sensitive to `r`; a small change makes level 20 unreachable;
  hard to reason about without a spreadsheet; punishing for casual learners.

### Option E — Hybrid

Quadratic for levels 1–20, exponential after.

- **Pros:** friendly onboarding, prestigious endgame.
- **Cons:** two formulas, a discontinuity to test, more explanation.

### Comparison

| Criterion | A | B | C | D | E |
| --- | --- | --- | --- | --- | --- |
| Unlimited | ✗ | ✓ | ✓ | ✓ | ✓ |
| Simple to explain | ✓ | ✓ | ✓ | ✗ | ✗ |
| Matches current feel | ✓ | ✗ | ✓ | ✗ | ✓ |
| Easy to balance | ✓ | ✓ | ✓ | ✗ | ✗ |
| Testable closed form | ✓ | ✓ | ✓ | ✓ | partial |
| Late-game prestige | ✗ | ✗ | medium | high | high |

### Parameters that must be decided with the formula

1. `a` — curve steepness (XP per level²).
2. `b` — early-level offset.
3. Per-event XP values (`reward_rules`) — the curve is meaningless without them.
4. Daily XP cap, if any.
5. Whether XP can be lost/reversed (see D-05).
6. Whether achievements' XP counts toward levels (today it does — VERIFIED:
   `learner_xp()` sums the whole ledger).

**Recommendation:** Option C with `a` and `b` stored in `gamification_config`,
and the existing table reproduced as a regression fixture so migration does not
change any current learner's level unexpectedly.

**Status:** REQUIRES APPROVAL. Do not implement T04 until the formula and the
six parameters are approved.

---

## D-02 — XP reward values per event

The engine needs a number for every event type: lesson, quiz, course, project,
challenge, dataset, darycheh, community post/reply, quest, competition, league,
season.

- **Options:** reuse current values only (projects already carry XP in
  `catalog.json`; achievements carry XP in the catalogue), or define a new
  table of values.
- **Constraint:** current project XP must not change for existing completions.
- **Recommendation:** `reward_rules` starts with **zero** for every new event
  except those that already pay today; values are then approved in one pass.
  A zero rule means “recorded, not rewarded”, which is a safe default.
- **Status:** REQUIRES APPROVAL.

---

## D-03 — NEXA earning sources and rates

The brief lists verified education, quests, competitions, events and “other
approved activities”. It does not give rates.

Questions:

1. Which events pay NEXA at launch? (Recommendation: quests, achievements,
   competitions, leagues, season — **not** every lesson, to keep NEXA scarce.)
2. Is there a daily/weekly NEXA cap?
3. Does a reversed XP event reverse its NEXA too? (Recommendation: yes, via a
   compensating debit, never by editing.)
4. Can NEXA be purchased with money? The brief says “may be considered in the
   future, but must not be implemented or assumed”. **Not in this epic.**

**Status:** REQUIRES APPROVAL.

---

## D-04 — NEXA → real-money relationship

- NEXA must not buy competitive advantage (brief).
- If NEXA is ever sold, consumer-protection and tax questions arise; Iran’s
  regulatory context is outside this document.
- **Recommendation:** treat NEXA as a closed-loop cosmetic currency for this
  epic; no cash-out, no purchase, no transfer between users.
- **Status:** REQUIRES APPROVAL (policy), and **UNKNOWN** for legal/tax review.

---

## D-05 — Reversals and negative XP

Today XP is only added; `project_completions` and `user_achievements` are
one-way (VERIFIED). New sources (community, competitions) can be invalidated by
moderation or disqualification.

Options:

| Option | Behaviour | Consequence |
| --- | --- | --- |
| A. No reversal | invalid content keeps its XP | simple, but rewards abuse |
| B. Compensating XP row | new row with a negative effect represented by `reversal_of` | auditable, totals drop, level can drop |
| C. Clawback only for NEXA | XP stays, currency is removed | protects level prestige, weakens economy |
| D. Manual admin reversal | only an administrator reverses | controlled, slow |

**Recommendation:** B for NEXA and XP, with a rule that a reversal never takes
a balance below zero (the debit is capped or refused and flagged for admin).
Whether a level can go **down** is a product question: **REQUIRES APPROVAL**.

**Status:** REQUIRES APPROVAL.

---

## D-06 — League structure

Not established in the brief beyond “monthly” and “promotion/demotion”.

Must decide:

1. Tier names and count (e.g. 4–6 tiers). Names are product/brand decisions.
2. Tier size (members per league group) and grouping method (score band, random,
   activity-based).
3. Promotion and demotion slots per tier.
4. Score source: XP earned in the month, or a weighted activity score.
5. Caps per source to prevent farming.
6. Tie-breaking rule.
7. What a new learner's starting tier is.
8. Whether a learner can be in more than one league (recommendation: no).

**Recommendation:** 5 tiers, 30 members per group, top 5 promote, bottom 5
demote, score = verified XP in the period with per-source caps, ties broken by
earlier achievement of the score, new learners start in the lowest tier.

**Status:** REQUIRES APPROVAL. T11 must not ship with invented names or counts.

---

## D-07 — Season length, anchor and reward ladder

The brief fixes a season at three months, but not:

1. Calendar anchor: Jan–Mar / Apr–Jun / Jul–Sep / Oct–Dec, or a rolling
   90-day cycle from launch.
2. Points source: XP, quests, league results, or a season-specific currency.
3. Number of levels per track.
4. Reward per level and per track.
5. Whether the premium track is longer than the free track.
6. Whether unclaimed rewards expire at season end.

**Recommendation:** calendar quarters in UTC, points = XP earned inside the
season window (excluding backfill), 30 levels per track, free rewards every 3
levels, premium every level, unclaimed rewards expire at season close but are
shown for 30 days.

**Status:** REQUIRES APPROVAL.

---

## D-08 — Season premium entitlement model

This is the most consequential decision. The brief says Premium can be obtained
through a seasonal purchase **or** an active Pro subscription, and that an
expired subscription must not automatically revoke already claimed rewards.

### Option 1 — Live check at claim time (recommended)

Premium is true when `entitlement_effective_plan(user)='pro'` **at the moment
of the claim**, or a seasonal purchase is active. Already claimed rewards are
permanent.

- **Pros:** no duplicated entitlement; matches the existing subscription
  system; simple to reason about; expiry blocks future claims only.
- **Cons:** a learner who lapses mid-season loses access to unclaimed premium
  rewards; feels harsh if they paid for Pro most of the season.

### Option 2 — Snapshot at season start

Premium state is captured when the season starts; later changes do not matter.

- **Pros:** predictable for the whole season.
- **Cons:** a learner who subscribes after the start gets nothing; a learner
  who cancels keeps premium; requires a snapshot job (no scheduler exists).

### Option 3 — Snapshot at first premium claim

The first premium claim records the entitlement and unlocks the track until
season end.

- **Pros:** generous; one decision per learner.
- **Cons:** a one-day Pro subscription unlocks a whole season; easy to game;
  harder to explain.

### Option 4 — Seasonal purchase only

Pro does not grant the premium track; only a separate purchase does.

- **Pros:** clean revenue.
- **Cons:** contradicts the brief (“or an active Pro subscription”).

### Comparison

| Criterion | 1 | 2 | 3 | 4 |
| --- | --- | --- | --- | --- |
| Matches brief | ✓ | ✓ | ✓ | ✗ |
| No duplicate entitlement | ✓ | ✗ | ✗ | ✓ |
| Fair to late subscribers | ✗ | ✗ | ✓ | n/a |
| Resistant to gaming | ✓ | ✓ | ✗ | ✓ |
| Needs a scheduler | ✗ | ✓ | ✗ | ✗ |
| Simple to explain | ✓ | ✓ | ✗ | ✓ |

**Recommendation:** Option 1, with two mitigations: (a) a learner who lapses
keeps every claim already made; (b) the UI shows exactly which premium rewards
are still claimable and why. A seasonal purchase is stored in
`season_progress` (`premium_source='purchase'`, `premium_until`), **not** as a
`subscriptions` row.

**Status:** REQUIRES APPROVAL. T12 cannot start without it.

---

## D-09 — Revocation of claimed rewards

The brief says: “Do not assume that an expired subscription should
automatically revoke already claimed rewards.”

- **Recommendation:** a claim is permanent. Expiry, cancellation, refund or
  disqualification do not remove an item from inventory or XP from the ledger
  unless an explicit admin reversal is performed (D-05).
- **Consequence:** a learner who claims a premium reward during a one-day Pro
  subscription keeps it. If that is unacceptable, Option 3 of D-08 must be
  rejected and a minimum-subscription-duration rule added.
- **Status:** REQUIRES APPROVAL, but the default in this blueprint is
  **permanent claims**.

---

## D-10 — Mystery boxes

The brief allows considering them but forbids implementing random mechanics in
this epic.

If approved later, the minimum requirements are:

1. Published probability table per box, versioned.
2. Server-side RNG with a recorded seed or draw id per opening.
3. Pity/guarantee rule if any.
4. Duplicate handling (convert to NEXA? refuse?).
5. Age/consumer-protection review.
6. An audit row per opening.

**Recommendation:** out of scope for this epic.

**Status:** REQUIRES APPROVAL.

---

## D-11 — Avatar art direction and character set

The brief fixes “modern, minimalist 2D”. Not fixed:

1. Number of base characters at launch.
2. Slot taxonomy (hair, face, outfit, accessory, background, frame).
3. Whether characters are items or a separate selection.
4. Asset format and size budget (the panel already uses WebP and versioned
   assets).
5. Whether avatars appear in the community, the learner directory and the
   public skill profile.

**Recommendation:** 4 characters, 6 slots, characters as items, WebP layers,
avatar shown in the panel and the public profile but not as a replacement for
the profile photo.

**Status:** REQUIRES APPROVAL.

---

## D-12 — Competitions

Not established:

1. Cadence (weekly, monthly, seasonal).
2. Format (workspace challenge, quiz, data task, open project).
3. Evaluation (automatic assessment, admin rubric, peer).
4. Team vs individual.
5. Registration limits and eligibility (plan, level).
6. Anti-cheat policy (duplicate accounts, solution sharing, plagiarism).
7. Rewards and whether they count toward leagues.

**Recommendation:** monthly individual workspace challenges, automatic
assessment where possible, admin review for open projects, rewards in
XP + NEXA + a badge, competition results contribute to league score with a cap.

**Status:** REQUIRES APPROVAL.

---

## D-13 — Community rewards on/off

Community activity is the easiest thing to farm. Today the achievement metrics
already count published posts and replies (VERIFIED `learner_achievement_metrics`).

Options:

- **A.** No XP/NEXA for community; achievements only.
- **B.** Small capped rewards, behind a feature flag.
- **C.** Rewards only for replies that receive a positive reaction or are
  accepted as an answer (requires an “accepted answer” feature that does not
  exist — UNKNOWN).

**Recommendation:** A at launch, B after moderation tooling proves it can detect
spam.

**Status:** REQUIRES APPROVAL.

---

## D-14 — Certificates and discounts in this epic

The brief lists them as future integrations. They are not part of the core
gamification loop and depend on commerce.

- **Recommendation:** keep them in the roadmap (T16) but **outside** the first
  release; do not create tables until the task starts.
- **Status:** REQUIRES APPROVAL (scope).

---

## D-15 — Retention windows

- `gamification_events`: 24 months, then aggregate (proposed).
- `gamification_audit_logs`: 24 months; financial entries forever.
- `competition_submissions`: forever for anti-cheat (proposed).
- Ledgers and claims: forever (required).

**Status:** REQUIRES APPROVAL.

---

## D-16 — NEXA display and naming

- The currency is **NEXA / نکسا** (fixed by the brief).
- Open: symbol/icon, whether the amount is always shown with the Latin name,
  whether a Persian plural is used, and whether the balance appears in the
  header next to XP.
- **Recommendation:** header shows XP; NEXA appears on the profile and shop to
  avoid crowding the panel header (which already carries level, XP and bell).

**Status:** REQUIRES APPROVAL.

---

## Decision log template

When a decision is approved, record it here with: id, decision, date, approver,
and the document section it changes. Until then, every item above remains open
and no task may assume an answer.
