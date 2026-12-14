# Global Skill Medal

Status: **IMPLEMENTED** in task 04-A.1. Module: `src/medals.php`. Tables:
`medal_ranks`, `user_medals`, `user_medal_history` (migration `040_badges_tiers_medals`).

## 1. What a medal is

One overall Skill Medal per learner, representing verified skill standing. It is
independent of XP and of the badge count: the module reads neither. There are no
per-domain medals (no "Python medal", no "AI medal"); the specification forbids
them and nothing in the schema could represent them.

## 2. Rank catalog — seven approved ranks

Names and order are final. They live in `medal_ranks` (seeded from
`database/seeds/gamification/catalog.php`), never in code branches.

| Order | Identifier | Persian title | English title |
| --- | --- | --- | --- |
| 1 | `copper` | کارآموز | Copper |
| 2 | `bronze` | در حال رشد | Bronze |
| 3 | `silver` | توانمند | Silver |
| 4 | `gold` | حرفه‌ای | Gold |
| 5 | `platinum` | پیشرفته | Platinum |
| 6 | `diamond` | نخبه | Diamond |
| 7 | `titanium` | استثنایی | Titanium |

Descriptions and `artwork_ref` ship empty: no official copy and no artwork path
has been provided. `artwork_ref` exists as optional metadata; nothing invents a
file path, and the frontend's grayscale/full-colour behaviour is its own concern.

## 3. No-rank state

A learner without a medal is represented by the **absence** of a `user_medals`
row. No Copper row is written on registration, on first login or by any default.
`medal_read()` and `GET /gamification/medal` return `"earned": false` and
`"rank": null` for that learner.

## 4. One current medal per learner

`user_medals.user_id` is the primary key. A second current medal for the same
learner is refused by the database, not only by code.

## 5. Assignment service

`medal_assign($userId, $rankKey, $reason, $source, $assignedBy, $actorId)`:

1. validates the learner;
2. validates the rank exists and is active;
3. validates the reason (8–500 characters) and the source slug;
4. reads the current rank;
5. returns `already` when the requested rank is the current one — no second
   history row;
6. otherwise updates `user_medals` and inserts `user_medal_history` in **one
   transaction**;
7. returns `{ok, reason, message, previous, rank, changed}`.

`medal_assign_authorized()` wraps it with an administrator check: an active row
in `admin_accounts` is required and the admin id is recorded in the history. It
throws `InvalidArgumentException` when the actor is missing, unknown or disabled
— the same mechanism `gamification_event_retry()` uses.

Reasons returned: `user_not_found`, `invalid_rank`, `rank_inactive`,
`invalid_reason`, `invalid_source`, `invalid_actor`, `already`, `assigned`.

**There is no HTTP route that assigns a rank.** `src/router.php` exposes only the
read route below.

## 6. History

`user_medal_history` is append-only: learner, previous rank, new rank, reason,
source, rule version, actor type and id, timestamp. It is never pruned and never
updated. A future demotion or revocation policy would append a row; none is
implemented, because none is approved.

## 7. Automatic calculation

`medal_auto_enabled = 0`. This module contains no scoring function, no
threshold, no event handler and no scheduled recalculation. Turning the switch on
changes nothing today, deliberately: there is no approved formula to run.
See the PENDING register in `gamification-architecture-evolution.md`.

## 8. API

`GET /gamification/medal` — read-only, session-scoped, `Cache-Control:
private, no-store`, 401 JSON without a session.

Learner without a rank:

```json
{"ok":true,"data":{
  "earned":false,
  "rank":null,
  "history":[],
  "ranks":[
    {"key":"copper","order":1,"title":"کارآموز","title_en":"Copper","earned":false},
    {"key":"bronze","order":2,"title":"در حال رشد","title_en":"Bronze","earned":false},
    {"key":"silver","order":3,"title":"توانمند","title_en":"Silver","earned":false},
    {"key":"gold","order":4,"title":"حرفه‌ای","title_en":"Gold","earned":false},
    {"key":"platinum","order":5,"title":"پیشرفته","title_en":"Platinum","earned":false},
    {"key":"diamond","order":6,"title":"نخبه","title_en":"Diamond","earned":false},
    {"key":"titanium","order":7,"title":"استثنایی","title_en":"Titanium","earned":false}
  ],
  "auto_enabled":false,
  "rules_version":1
}}
```

Learner with a rank (`rank` carries the assignment and its catalog copy):

```json
{"ok":true,"data":{
  "earned":true,
  "rank":{
    "key":"silver","order":3,"title":"توانمند","title_en":"Silver",
    "description":"","description_en":"","artwork_ref":null,
    "assigned_at":"2026-12-14 10:00:00",
    "reason":"پروژه‌های تأییدشده سطح توانمند",
    "source":"manual","rule_version":1,"assigned_by":"admin"
  },
  "history":[
    {"previous_rank":null,"previous_title":null,"new_rank":"silver","new_title":"توانمند",
     "new_title_en":"Silver","reason":"پروژه‌های تأییدشده سطح توانمند","source":"manual",
     "rule_version":1,"assigned_by":"admin","created_at":"2026-12-14 10:00:00"}
  ],
  "ranks":[
    {"key":"copper","order":1,"title":"کارآموز","title_en":"Copper","earned":false},
    {"key":"silver","order":3,"title":"توانمند","title_en":"Silver","earned":true}
  ],
  "auto_enabled":false,
  "rules_version":1
}}
```

(The `ranks` array above is shortened; the real response lists all seven.)

## 9. CLI

```bash
php tools/gamification_medals.php ranks
php tools/gamification_medals.php user 123
php tools/gamification_medals.php history 123 --limit=20
php tools/gamification_medals.php assign 123 silver \
    --admin=1 --reason="پروژه‌های تأییدشده سطح توانمند" --source=manual
php tools/gamification_medals.php summary
```

`assign` refuses without `--admin` pointing at an existing, active
administrator; every attempt is written to `gamification_audit_logs`.

## 10. Security

| Threat | Control |
| --- | --- |
| Client assigns a rank | No HTTP route exists |
| Client forges the learner | The user id is a CLI argument or a trusted backend value; the read API uses the session |
| Unauthorized operator | `medal_assign_authorized()` requires an active admin account |
| Duplicate current medal | `user_medals.user_id` primary key |
| Lost history | Append-only table, written in the same transaction |
| Sensitive data in logs | Logs carry ids, rank keys and rule version only |
