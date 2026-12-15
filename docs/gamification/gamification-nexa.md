# NEXA virtual currency

**Built in task 04-C.** NEXA is the official virtual currency of Noventix. It is
a separate economy: not XP, not a medal, not an achievement reward. No earning
or spending rule is active.

| Item | Value |
| --- | --- |
| Table | `nexa_transactions` (append-only ledger) |
| Migration | `database/migrations/041_nexa_wallet.{sqlite,mysql}.sql` |
| Module | `src/nexa.php` |
| Read API | `GET /gamification/nexa?page=1&per_page=10` |
| Operator CLI | `tools/gamification_nexa.php` (`balance`, `history`, `adjust`, `stats`) |
| Write API | **none** — no HTTP route can change a balance |
| Tests | `tools/tests/tests-nexa.php` (`nexa` suite) |

## Ledger model

The balance is never stored. `nexa_balance($userId)` is
`SUM(amount)` over the learner's rows, so the balance can never disagree with
its history.

Each row is one signed movement:

| `kind` | Sign | Meaning |
| --- | --- | --- |
| `earn` | `amount > 0` | a credit |
| `spend` | `amount < 0` | a debit |
| `adjust` | `amount <> 0` | an operator correction (either sign) |

Constraints enforced by the schema (SQLite and MySQL):

* `CHECK(amount <> 0)` and the sign/kind check above;
* `CHECK(length(trim(reason)) >= 3)`;
* `UNIQUE(user_id, source, source_key)` — a repeated post with the same source
  identity is a no-op, not a second credit (both engines allow several NULL
  `source_key` rows, so a movement without a key is not blocked by it);
* `FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE`;
* `actor_id` points at the administrator account for an operator adjustment.

Indexes: `(user_id, id)` for the learner's history and `(created_at)` for
diagnostics.

## Module API (`src/nexa.php`)

Reading:

* `nexa_balance(int $userId): int` — derived balance.
* `nexa_totals(int $userId): array` — `earned`, `spent`, `entries`.
* `nexa_summary(int $userId): array` — `currency`, `balance`, `earned_total`,
  `spent_total`.
* `nexa_history(int $userId, int $page, int $perPage): array` — newest first,
  `perPage` capped at 50; each entry: `id`, `amount`, `kind`, `direction`
  (`credit` / `debit` / `adjust`), `reason`, `source`, `created_at`.
* `nexa_read(int $userId, int $page, int $perPage): array` — the API payload:
  summary + `transactions`, `total`, `page`, `pages`, `per_page`.

Writing (trusted backend only):

* `nexa_credit($userId, $amount, $reason, $source, $sourceKey, $actorId)` →
  kind `earn`, requires `amount > 0`.
* `nexa_debit($userId, $amount, $reason, $source, $sourceKey, $actorId)` →
  kind `spend`, requires `amount > 0`, stores `-amount`.
* `nexa_adjust_authorized($userId, $amount, $reason, $adminId, $source, $sourceKey)`
  → kind `adjust`, requires an **active** `admin_accounts` row, writes a
  `gamification_audit_logs` row with `subject_type='nexa'` (accepted, duplicate
  or rejected) and logs the movement after the commit.

Every post returns `['ok', 'reason', 'message', 'entry_id', 'balance',
'duplicate']`. A duplicate key returns `ok=true, duplicate=true` with the
existing entry id and the unchanged balance.

### Balance integrity

* **Never negative.** For SQLite the balance check and the insert are one
  statement (`INSERT … SELECT … WHERE (SELECT SUM(amount) …)+? >= 0`), atomic
  under SQLite's write lock. For MySQL the learner's row is locked with
  `SELECT … FOR UPDATE` inside a transaction before the check and insert.
  The `nexa` suite drives four parallel workers: exactly one debit of 80 from
  100 succeeds, the other three get `insufficient_balance`, and the balance is 20.
* **No duplicate.** The unique key is the guard; a concurrent race is caught as
  a unique violation and reported as a duplicate. A four-worker concurrent credit
  with the same key writes exactly one row.
* **Authoritative.** The client never sends an amount or a balance.

### Diagnostics

* `nexa_consistency_report()` — learners whose ledger sums below zero (healthy:
  empty array).
* `nexa_stats()` — entry count, holders, credited/debited totals, negative
  balances.

## Read API

`GET /gamification/nexa` — session authenticated, scoped to the signed-in
account (no user parameter), `Cache-Control: private, no-store`.

```json
{
  "ok": true,
  "data": {
    "currency": "NEXA",
    "balance": 100,
    "earned_total": 120,
    "spent_total": 20,
    "transactions": [
      {"id": 2, "amount": -20, "kind": "spend", "direction": "debit",
       "reason": "…", "source": "manual", "created_at": "2026-12-15 10:00:00"}
    ],
    "total": 2,
    "page": 1,
    "pages": 1,
    "per_page": 10
  }
}
```

Unauthenticated: `401 {"ok":false,"error":{"code":"unauthenticated","message":"ورود لازم است."}}`.
There is no POST route and no mutation endpoint.

## Operator CLI

The CLI reuses the same authorization rule as the medal tool:

```
php tools/gamification_nexa.php balance <user-id>
php tools/gamification_nexa.php history <user-id> [--limit=50]
php tools/gamification_nexa.php adjust <user-id> <signed-amount> --admin=<id> --reason="..." [--source=manual] [--key=...]
php tools/gamification_nexa.php stats
```

`adjust` requires an active administrator account, a reason of 3–200
characters, refuses a result below zero, and is idempotent through `--key`.

## What is deliberately not active

| Decision | State |
| --- | --- |
| How NEXA is earned | no rule, no event handler |
| What a cosmetic costs | no price, no catalogue |
| Spending / purchase flow | no endpoint, no button |
| Reward amounts | none |

These need explicit product approval. The ledger infrastructure is ready for a
future approved rule, which would call `nexa_credit()` / `nexa_debit()` from
trusted backend code.

## Environment coverage

SQLite: verified by `tools/tests/tests-nexa.php`. MySQL: the migration and
constraints are written in MySQL syntax and reviewed statically, but no MySQL
server exists on the host — **NOT VERIFIED** for execution.

## Task 04 final — filters, transaction details and the wallet page

The ledger and its read model are unchanged: `nexa_transactions` remains the
single source of truth and the balance is still `SUM(amount)`.

### Read API

`GET /gamification/nexa` accepts:

| Query | Values | Notes |
| --- | --- | --- |
| `filter` | `all` (default), `incoming`, `outgoing` | incoming = positive rows, outgoing = negative rows |
| `from` / `to` | `YYYY-MM-DD` | inclusive UTC date range; `from <= to` |
| `page` | integer ≥ 1 | clamped to the last page when too large |
| `per_page` | 1..50 (default 20) | |

Invalid filters return **422** `invalid_filter` with a Persian message. The
response keeps `balance`, `earned`, `spent`, `entries` and the current
`transactions` with the active filters echoed.

`GET /gamification/nexa/transaction/{id}` (authenticated, own wallet only)
returns one decoded entry or **404** `not_found` «تراکنش پیدا نشد.» when the id
belongs to another learner or does not exist. Unauthenticated requests get the
existing **401** JSON envelope.

Each decoded entry (`nexa_decode_entry()`) now carries, alongside the original
fields:

| Field | Meaning |
| --- | --- |
| `flow` / `flow_label` | `incoming`/`outgoing`, «دریافتی»/«مصرف‌شده» |
| `category` / `category_label` | derived from `kind` + `source`: adjustment, reward, course, challenge, lesson, assessment, system, other |
| `status` / `status_label` | `completed` / «موفق» — the ledger has no pending or failed state, and none is fabricated |
| `reference` | `NEXA-000001` (zero-padded id) |
| `title` | the stored `reason` |

Module functions: `nexa_list_filters()` (validation), `nexa_history()` (now
filtered), `nexa_entry($userId, $id): ?array`, `nexa_read()` (adds `filter`,
`from`, `to`). Write functions are unchanged; no HTTP route can credit or
debit.

### Wallet artwork

`public/assets/gamification/currency/nexa_wallet.jpg` — the supplied 3D wallet
artwork copied unchanged (original 1193×853). `NEXA_WALLET_ARTWORK` and
`nexa_wallet_artwork_url()` in `src/nexa_views.php` reference it. The existing
`nexa_coin.webp` remains the currency icon.

### Page

`src/nexa_views.php` renders `dashboard/gamification/nexa` with
`public/assets/nexa-wallet.css` and `public/assets/nexa-wallet.js`; see
`gamification-ui.md` for the layout, filters, details panel and states.
