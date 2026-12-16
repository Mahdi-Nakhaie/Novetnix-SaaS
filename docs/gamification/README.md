# Gamification

Task 01 produced the blueprint, task 02 built the event engine, task 03 built
the XP domain and the unlimited level curve on top of it, task 04-A built the
first badge backend, task 04-A.1 added badge tiers, the separate medal module
and the approved catalogs, task 04-C added the NEXA ledger and the
complete learner-facing UI (overview, earned-only badges, medal, wallet), and
task 04 final delivered قلمرو من, the independent NEXA wallet page, selected
profile badges, community medal integration and a read-only medal evaluation
proposal. Task 05 built the automatic Skill Medal engine: verified evidence,
the versioned policy table, the server-side Skill Score, one-step gated
promotion through the existing medal service, promotion notifications and the
medal progress UI. The engine ships off and promotion policy version 1 is
inactive (**REQUIRES PRODUCT APPROVAL**). The
documents marked "Built in task …" describe code; the rest is still design.

| Document | Contents |
| --- | --- |
| [gamification-architecture.md](gamification-architecture.md) | Current architecture audit, integration matrix, target layers, dependency graph |
| [gamification-database-design.md](gamification-database-design.md) | Every proposed table, constraints, indexes, migration and retention |
| [gamification-event-catalog.md](gamification-event-catalog.md) | Event contract, catalogue, processing pipeline, idempotency, examples |
| [gamification-api-design.md](gamification-api-design.md) | Endpoint groups, validation, errors, idempotency |
| [gamification-security.md](gamification-security.md) | Threat model and controls mapped to the existing code |
| [gamification-implementation-roadmap.md](gamification-implementation-roadmap.md) | Tasks T02–T17 with dependencies, scope and acceptance criteria |
| [gamification-event-engine.md](gamification-event-engine.md) | **Built in task 02**: the event engine's contract, lifecycle, idempotency, audit and operator CLI |
| [gamification-xp-system.md](gamification-xp-system.md) | **Built in task 03**: the XP ledger, the domain service, the read API and the admin grant |
| [gamification-level-progression.md](gamification-level-progression.md) | **Built in task 03**: the versioned curve, the level inverse and the level history |
| [gamification-xp-reward-rules.md](gamification-xp-reward-rules.md) | **Built in task 03**: the rule table, the event mapping and the values still awaiting approval |
| [gamification-xp-event-integration.md](gamification-xp-event-integration.md) | **Built in task 03**: handlers, emitters, transaction boundaries and duplicate protection |
| [gamification-badges.md](gamification-badges.md) | **Built in task 04-A**: the first badge backend (single-tier). Its schema section is superseded by the architecture evolution document |
| [gamification-architecture-evolution.md](gamification-architecture-evolution.md) | **Built in task 04-A.1**: the final four-system architecture, badge and tier catalogs, tier configuration, progression policy, schema, migration and seed procedures, API contracts, security and test results |
| [gamification-medal.md](gamification-medal.md) | **Built in task 04-A.1**: the global Skill Medal, the seven ranks, no-rank state, the assignment service and its API |
| [gamification-nexa.md](gamification-nexa.md) | **Built in task 04-C**: the NEXA virtual currency — ledger schema, module API, read endpoint, operator CLI, invariants and what stays inactive |
| [gamification-ui.md](gamification-ui.md) | **Built in task 04-C**: the gamification UI — overview, achievements, progress, earned-only badge artwork, medal and NEXA wallet, assets, motion and responsiveness |
| [gamification-medal-evaluation-proposal.md](gamification-medal-evaluation-proposal.md) | **Built in task 04 final (NOT ACTIVE)**: proposed automatic medal evaluation — criteria, weights, thresholds, read-only simulator and staging simulation; REQUIRES PRODUCT APPROVAL |
| [gamification-skill-medal-engine.md](gamification-skill-medal-engine.md) | **Built in task 05**: automatic Skill Medal engine — verified evidence, policy versions, Skill Score, one-step gated promotion, Copper initialization, promotion notifications and UI; automatic promotion REQUIRES PRODUCT APPROVAL |
| [gamification-open-decisions.md](gamification-open-decisions.md) | Decisions that need product approval, with options and consequences |

Labels used throughout: **VERIFIED**, **PROPOSED**, **UNKNOWN**,
**REQUIRES APPROVAL**. A claim is only VERIFIED when a source file, table or
route is named for it.

Read in this order: architecture → open decisions → database → events → API →
security → roadmap. The remaining open decisions block the reward values (D-02),
the reversal policy (D-05) and the season model (D-08, D-12); everything built so
far works without them and pays nothing until they are answered.
