# Gamification

Task 01 produced the blueprint; task 02 built the event engine described in it.
Everything else in these documents is still design, not code.

| Document | Contents |
| --- | --- |
| [gamification-architecture.md](gamification-architecture.md) | Current architecture audit, integration matrix, target layers, dependency graph |
| [gamification-database-design.md](gamification-database-design.md) | Every proposed table, constraints, indexes, migration and retention |
| [gamification-event-catalog.md](gamification-event-catalog.md) | Event contract, catalogue, processing pipeline, idempotency, examples |
| [gamification-api-design.md](gamification-api-design.md) | Endpoint groups, validation, errors, idempotency |
| [gamification-security.md](gamification-security.md) | Threat model and controls mapped to the existing code |
| [gamification-implementation-roadmap.md](gamification-implementation-roadmap.md) | Tasks T02–T17 with dependencies, scope and acceptance criteria |
| [gamification-event-engine.md](gamification-event-engine.md) | **Built in task 02**: the event engine's contract, lifecycle, idempotency, audit and operator CLI |
| [gamification-open-decisions.md](gamification-open-decisions.md) | Decisions that need product approval, with options and consequences |

Labels used throughout: **VERIFIED**, **PROPOSED**, **UNKNOWN**,
**REQUIRES APPROVAL**. A claim is only VERIFIED when a source file, table or
route is named for it.

Read in this order: architecture → open decisions → database → events → API →
security → roadmap. The open decisions block T04 and T12; nothing else should
start before they are answered.
