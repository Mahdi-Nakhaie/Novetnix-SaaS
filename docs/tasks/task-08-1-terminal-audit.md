# T08.1 — Terminal Architecture & Integration Audit

Status: audit only. No production code, schema, dependency or configuration was changed.
Date: 2026-11-27. Evidence gathered from the repository at `dev` (HEAD `2ed6a01`) and from the
registered server `62.60.191.247` at `/var/www/noventix`.

---

## 0. Method and limits of this audit

- **Code evidence** = the file and line actually read in this session (repo path given).
- **Runtime evidence** = a bounded request executed against the live service; the marker
  `[RT]` marks every such fact and says what was run.
- Nothing marked `[RT]` is claimed as runtime-verified.
- Secrets were never printed. The runner token was read from the FPM pool file into an
  environment variable inside one shell command, used, and discarded; only booleans and the
  `GET /health` payload appear below.
- No browser was started (platform prohibition); front-end behaviour is judged from code and
  from the existing harness suites, not from a live browser.

---

## A. Current state (per component)

| Component | State | Evidence |
|---|---|---|
| Python runner service deployed and listening | **PASS** | `[RT]` `systemctl is-active noventix-runner` → active; `ss -ltnp` shows `127.0.0.1:8091` (python3) |
| PHP → runner transport | **PASS** | `src/workspace.php:348` HTTPS-only, no redirect, 2 s connect / 5 s total, 8 MiB cap, Bearer token |
| PHP → runner authentication | **PASS** | `services/python-runner/server.py:401` `hmac.compare_digest`; token ≥32 chars enforced at `:464` |
| Runner listening surface | **PASS** | `[RT]` loopback only; TLS terminated by nginx on `127.0.0.1:8443` (`/etc/nginx/sites-available/noventix-runner`), backend `127.0.0.1:8091` |
| gVisor isolation | **PASS** | `[RT]` `docker info` registers `runsc`; `[RT]` one-off `--runtime=runsc` run reported `Linux version 4.19.0-gvisor`, uid 65532, only `lo` interface; `[RT]` `GET /health` → `"isolation":"gvisor"` |
| cgroups v2 (required by the runner's startup gate) | **PASS** | `[RT]` `docker info` → `cgroup 2`; gate at `server.py:470` |
| Container privilege restrictions | **PASS** | `server.py:61–78`: `--pull=never`, `--network=none`, `--read-only`, `--user=65532:65532`, `--cap-drop=ALL`, `--security-opt=no-new-privileges`, `--pids-limit=64`, `--cgroupns=private`, `noexec` tmpfs, `--ulimit` core/nofile/cpu |
| Image pinned by digest | **PASS** | systemd `RUNNER_IMAGE=noventix/python-runner@sha256:873123…`; `docker_command()` rejects anything not `…@sha256:<64>` |
| Startup runtime probe (python + package set) | **PASS** | `server.py:472–489`; `[RT]` `/health` returns python 3.12.16 and the exact `PACKAGES` map |
| Workspace project ownership checks | **PASS** | `ws_owned()` used on every terminal path (`src/workspace.php:716, 784, 847–850`) |
| Session ownership scoping | **PASS** | `ws_terminal_session()` filters `id AND owner_id AND project_id` (`src/workspace_terminal.php:34`) |
| Terminal session layer (open/state/close/expiry/budget) | **PASS** | `src/workspace_terminal.php:17–85`; tables in `database/migrations/011_workspace_terminal_sessions.{sqlite,mysql}.sql` |
| Terminal front-end panel | **PASS** | markup `src/workspace_views.php:539`; controller `public/assets/workspace.js:922–1184` |
| Free/Pro entitlement enforcement server-side | **PASS** | `src/entitlements.php:336–359`; gate at `src/workspace_terminal.php:45` and `:66` |
| Runner source reproducible from the repository | **FAIL** | `[RT]` md5 of `server.py`, `bootstrap.py`, `terminal.py` on the server ≠ repo (see C-1) |
| Plan execution-time ceiling honoured inside the sandbox | **FAIL** | `[RT]` 60 s plan limit → killed at ~25 s (see C-2) |
| Usage metering of memory/CPU | **PARTIAL** | `[RT]` `peak_memory_bytes` and `cpu_millis` returned as `0` on two live runs; only wall clock is usable |
| Session cleanup on project delete / retention | **PARTIAL** | `ws_terminal_purge()` defined (`src/workspace_terminal.php:83`) but never called (no caller) |
| Command working-directory persistence | **FAIL** | `cd` exists only in the deployed `terminal.py`; nothing carries the directory to the next command (see C-5) |
| Interactive streaming output | **MISSING** | result is read once when the job settles; no incremental stream (`workspace/run-state`, `src/workspace.php:426`) |
| Terminal backend test suite | **PARTIAL** | `tools/tests/tests-terminal.php` covers most paths but asserts `cd` behaviour the repo file cannot satisfy (see C-6) |
| Terminal UI contract test | **PASS** | `tools/tests/tests-terminal-ui.php` asserts real page markup and the endpoints the panel calls |

---

## B. Execution flow (actual, end to end)

### B.1 Terminal command

1. **Front-end** `public/assets/workspace.js:1175` — form submit → `termRun(command)` (`:1083`).
   Saves pending edits first (`save()`), then POSTs `/workspace/run` with
   `{request_key: uuid, entrypoint, terminal_command, terminal_session, assess:'0'}` (`:1092`).
2. **Router** → `src/workspace.php:745` `workspace/run` (POST; account loaded at `:668`,
   CSRF validated centrally in `src/app.php:571`).
3. **Validation** `:747–755`: command ≤2000 chars and no NUL; a session UUID is mandatory when
   a command is present and vice versa; both must be well-formed; entrypoint becomes the
   reserved `noventix_terminal.py`.
4. **Plan gates** `:761` (non-terminal runs only), `:781` concurrent ceiling from
   `entitlement_quota(...,'concurrent_runs')`, `:788` rolling 5-hour run budget,
   `:792` `ws_terminal_admit()` (session open + per-session command budget).
5. **Snapshot** `:796–802`: the deployed `services/python-runner/terminal.py` source is read
   from disk, the user command is appended as a base64 literal, and the pair becomes the
   entrypoint file of this run's file manifest. The user command is never interpolated as code.
6. **Run row** `:819` `workspace_runs` insert (revision guard at `:793`), usage reservation at
   `:825` — same transaction, under `ws_lock_user`.
7. **Session budget** `:831` recorded after commit.
8. **Dispatch** `:832–841`: `POST /jobs` to the runner with `owner`, `request_id=p<project>-<uuid>`,
   the materialised manifest, and plan limits
   (`memory_mb`, `cpu_millis`, `seconds`, `concurrent_runs`) from `PLANS`.
9. **Runner** `server.py:212` `Queue.submit` → per-owner concurrency, global caps
   (32 active, 500 rows), spooled payload hashed with sha256 → `worker()` claims serially →
   `execute()` (`:98`) → `docker create … --runtime=runsc` (`:61`) → `docker start -a -i` →
   file manifest and entrypoint written into the sandbox by `bootstrap.py` → child python runs
   the terminal program → JSON result on stdout.
10. **Back** `src/workspace.php:426` `workspace/run-state` (GET, id-scoped by `ws_run_owned`) →
    `ws_run_sync()`: state allowlist, exit-code normalisation (`:396–401`), files re-validated
    through `ws_manifest`, usage settled exactly once (`:408–416`).
11. **Front-end** `poll()` → `termSettle()` (`workspace.js:1137`): stdout lines, stderr lines,
    then a footer `[state · exit N · elapsed]`. Rendered with `textContent` only.

### B.2 Stop

`workspace.js:1071` `termStop()` → POST `/workspace/cancel` → `src/workspace.php:855` →
`DELETE /jobs/{id}?owner=` → runner sets `cancelling` → worker sees `cancelled()` true →
kills the container and returns `cancelled`; a queued job is cancelled outright.

### B.3 Open / state / close

`/workspace/terminal-open|state|close` → `src/workspace.php:845–851` → `ws_terminal_*`.
A session stores project, owner, revision, command count and timestamps; it never executes
anything itself.

### B.4 Trust boundaries

| Boundary | Control | Where |
|---|---|---|
| browser → PHP | session cookie (HttpOnly, SameSite=Lax, Secure) + CSRF on POST | `public/index.php:3–9`, `src/app.php:571` |
| PHP → runner | Bearer token, constant-time compare, loopback TLS | `src/workspace.php:353`, `server.py:401` |
| runner → images | digest-pinned image, `--pull=never`, startup python/package probe | `server.py:61, 472` |
| sandbox → host | gVisor, read-only root, non-root uid 65532, no caps, no network, tmpfs `/workspace` (16 MiB) and `/tmp` | `server.py:70–78` |
| sandbox → project files | files are copied in as a manifest; only project files are present; nothing outside `/workspace` is mounted | `bootstrap.py:24–35` |

---

## C. Security findings

### Confirmed (code **and** runtime evidence)

**C-1 — High — The running runner is not the code in the repository.**
`[RT]` md5 comparison over SSH: `server.py` (repo `93850961…`, live `d10cd259…`),
`bootstrap.py` (`78bd2b62…` / `e8aa6520…`), `terminal.py` (`b55ce663…` / `8be78a33…`) all differ;
`policy.py`, `plotting.py` and `Dockerfile` are identical. The live `terminal.py` supports `cd`,
which has never existed in git (`git log -S"'cd'"` → empty). The live files are dated
2026-11-18/19, while the hardening commit for those same files, `f92153c`
(2026-11-25, "Keep the runner's queue draining and restore the plan's time ceiling"), is not
deployed. Consequence: the deployed runner is a hand-edited artifact; the repository cannot
reproduce production, and the hardening in `f92153c` is absent from the service that actually
runs user code.

**C-2 — High — The plan's execution-time ceiling is not enforced; Pro users are cut at 25 s.**
The live `bootstrap.py` hardcodes `time.monotonic() - started > 25`, and the live `server.py`
does not send a `seconds` value (`feed()` writes only `files` and `entrypoint`).
`[RT]` A job submitted with the Pro limits (`seconds=60`) and `time.sleep(35)` was reported
`timeout`, `exit_code=-9`, at 27.5 s wall clock with empty stdout. The UI then prints
«مهلت اجرا (۶۰ ثانیه) پایان یافت» (`workspace.js:1131`), so the message states a ceiling the
sandbox never gave. The repository version already fixes this (`bootstrap.py:27–31`,
`server.py:37 REPORT_GRACE_SECONDS`); it is simply not deployed.

**C-3 — Medium — A sandbox fault is reported as the user's fault.**
The live `bootstrap.py` (`__main__`) maps *any* internal exception to
`{'state':'artifact_limit', …}`. The repository maps it to `infrastructure_error`. An operator
cannot distinguish a real size-limit hit from a broken sandbox in the run history.

**C-4 — Medium — The runner serialises every user on one worker.**
`server.py:423` `ThreadPoolExecutor(max_workers=1)`. The queue admits up to
`concurrent_runs` jobs per owner (clamped to 4) and 32 active jobs globally, but only one
container ever runs at a time. A Pro account's advertised «۴ اجرای هم‌زمان» is therefore
request concurrency, not execution concurrency; two users' commands queue behind each other,
and a 60 s command blocks the queue for its whole duration.

**C-5 — Medium — `cd` is misleading and does not persist.**
The deployed `terminal.py` accepts `cd`, prints the new relative path, and returns; each
command is a fresh container, and neither `workspace.js` nor `src/workspace.php` carries a
working directory (`grep cwd` → no hit). The prompt is hardcoded `/workspace`
(`src/workspace_views.php:539`, `data-ws-term-path`). The user sees a path change that no
subsequent command honours.

**C-6 — Low — The backend terminal suite drifts from the code.**
`tools/tests/tests-terminal.php:289–292` asserts `cd` refusals («Only project-relative paths»,
«Not a directory»). The repository `terminal.py` has no `cd`, so those assertions cannot pass
against the repository state. The suite passes only against the deployed hand-edited file.

**C-7 — Low — Terminal sessions are never deleted.**
`ws_terminal_purge()` (`src/workspace_terminal.php:83`) has no caller; expired sessions are
only marked `expired` lazily on the next `ws_terminal_open()` (`:47`). Deleting a project leaves
its sessions behind. The table grows without bound; the FK in
`011_workspace_terminal_sessions` prevents the row from being orphaned by a project delete, so
the delete would fail on MySQL rather than silently orphan.

**C-8 — Low — Resource metering is effectively wall-clock only.**
`[RT]` two live runs reported `usage.peak_memory_bytes = 0` and `cpu_millis = 0` while taking
2–3 s. Under gVisor `getrusage(RUSAGE_CHILDREN)` returns zeros, so
`bootstrap.py:88–90` is measuring nothing. `ws_run_sync()` (`src/workspace.php:409–415`) falls
back to the ceiling for charging, which is conservative and correct, but any future memory/CPU
quota or fairness policy cannot be built on these numbers.

**C-9 — Informational — the terminal program is embedded per run.**
Each terminal run stores a copy of `terminal.py` (~5 KB) plus the command inside
`workspace_runs.snapshot_json` (`src/workspace.php:796–801, 819`). It is stripped from the
returned files before the browser sees it (`:394`), so it is not exposed, but it consumes the
plan's run-history byte quota.

**C-10 — Informational — `/health.isolation` is a constant.**
`server.py:406` returns `'isolation': 'gvisor'` as a literal. The genuine proof of gVisor is the
startup gate (`:470`) plus `--runtime=runsc` on every container, both of which are present;
the field itself proves nothing and should not be quoted as evidence on its own.

### Controls verified as holding (no finding)

- Cross-user / cross-project: run reads are scoped twice (`ws_run_owned` joins `projects.user_id`;
  runner `state()` filters `id AND owner`). Session lookups filter owner **and** project.
- Path traversal: `policy.valid_path` (no leading dot segment, no `..`, allow-listed extension,
  ≤160 chars) is applied on both sides (PHP manifest, runner manifest, bootstrap).
- Shell injection: operators are rejected before parsing; the command is base64, never
  concatenated into source.
- Network: `[RT]` only `lo` inside the container; `--network=none`.
- Secrets: `[RT]` sandbox environment contains only `HOME, LC_CTYPE, MPLBACKEND, MPLCONFIGDIR,
  OMP_NUM_THREADS, OPENBLAS_NUM_THREADS, PATH`; no DB DSN, no runner token, no API keys.
  The terminal program and the runner never read the application database.
- Output handling: stdout/stderr are capped (128 KiB capture, 64 KiB returned, 8 MiB runner
  cap) and rendered as text, not HTML.
- Request validation: unknown POST fields rejected (`:718, 725, 733`); UUID shapes enforced;
  idempotency by `(owner, request_id)` with a fingerprint that refuses reuse for a different
  snapshot (`server.py:236–241`).
- Cleanup: container removed in a `finally` (`server.py:193`); spooled input deleted on finish,
  cancel and restart; jobs older than 24 h pruned on submit; interrupted jobs on restart become
  `infrastructure_error` with their containers removed (`server.py:494–502`).

### Unverified risks (not claimed either way)

- **TLS trust to the runner**: PHP verifies the certificate by default (no
  `CURLOPT_SSL_VERIFYPEER=false` anywhere), and the call succeeded `[RT]`, so the private CA is
  trusted on the host. The CA's lifetime and rotation were not inspected.
- **MySQL path**: the terminal tables have both SQLite and MySQL migrations; production runs
  SQLite. MySQL behaviour (notably the FK on session delete, C-7) is read from the migration
  file, not executed.
- **Runner crash under load**: `f92153c` adds the pause-on-unreadable-queue behaviour; that
  behaviour is not in the deployed build, so its absence was not exercised as a failure.
- **Front-end under a real browser**: not exercised (platform prohibits browser automation).

---

## D. Terminal capability matrix

| Capability | Status | Evidence |
|---|---|---|
| Interactive command input | **exists** | `workspace.js:1175`; `input[data-ws-command]` `maxlength=2000` |
| STDOUT | **exists, terminal only** | `workspace.js:1141`; separated in `bootstrap.py:80–82` |
| STDERR | **exists, separated** | `workspace.js:1142`; `bootstrap.py` writes `/tmp/stderr` separately |
| Exit code | **exists** | `src/workspace.php:396–401` normalises, `workspace.js:1143` prints it |
| Session lifecycle | **exists** | open/state/close/expire, 30 min idle (`workspace_terminal.php:17`) |
| Run | **exists** | `/workspace/run` |
| Stop | **exists** | `workspace.js:1071` → `/workspace/cancel` |
| Timeout | **exists, wrong value** | enforced by sandbox at 25 s, advertised at 60 s (C-2) |
| Cancellation | **exists** | queue `cancelling` → container killed |
| Command history | **exists, client-side only** | `workspace.js:1160–1167` ArrowUp/Down over an in-memory array; lost on reload |
| Working directory | **MISSING (no persistence)** | `cd` prints a path nothing consumes (C-5) |
| Project file access | **exists** | manifest copied into `/workspace`; `ls/cat/pwd` and `python file.py` |
| Multiple execution requests | **exists, serialised** | per-owner + global caps, one worker (C-4) |
| Runner connection/error states | **exists** | locked panel, connect/disconnect, `data-state` chips (`workspace_views.php:539`) |
| Incremental/streaming output | **MISSING** | settle-time read only |
| Persistent server-side history | **MISSING** | nothing stores commands per user/project |
| True shell / process control (`&`, pipes, jobs) | **MISSING by design** | operators rejected (`terminal.py:36`) |

---

## E. Implementation blueprint for T08.2 / T08.3 / T08.4

Rules applied throughout: reuse the existing runner, the existing session table and the
existing `PLANS` table. No second execution system, no new plan constants in code.

### T08.2 — Make production match reviewed code and honour the plan ceiling

| Change | Reuse | Gap it closes |
|---|---|---|
| Deploy the repository's `server.py`, `bootstrap.py`, `terminal.py` (from `f92153c`) and restart `noventix-runner` | existing deploy pattern | C-1, C-2, C-3, C-6 |
| Keep the deployed `cd` **out** of the release, or keep it and implement the directory hand-off in T08.3 | `terminal.py` | C-5 |
| Add a startup assertion that the loaded files' sha256 equal the shipped ones | `main()` probe | C-1 regression |
| Rebuild the image from the repo `Dockerfile` and re-pin the digest in the unit | `RUNNER_IMAGE` | image/source alignment |

Acceptance: `md5sum` of the three files equals the repo; a 35 s command under Pro limits is
reported `timeout` at ≥60 s; a deliberately broken sandbox reports `infrastructure_error`;
`tests-terminal.php` passes against the repository copy without any `cd` assertion.

### T08.3 — Working directory and streaming (product capabilities)

| Change | Reuse | Gap |
|---|---|---|
| Persist the working directory **per session** (`cwd` column on `workspace_terminal_sessions`, validated against the project manifest) | existing session table | C-5 |
| Send it in the `/workspace/run` payload; prepend a validated `cd` inside the generated entrypoint | `terminal.py` / `bootstrap.py` | C-5 |
| Replace 5 s polling with a cursor read of the accumulating `stdout`/`stderr` (delta by byte offset) | `workspace/run-state` + runner `state()` | no streaming |
| Surface `cd`'s returned path in the prompt instead of the hardcoded `/workspace` | `data-ws-term-path` | C-5 |
| Purge sessions on project delete and add a retention sweep | `ws_terminal_purge()` | C-7 |

Acceptance: `cd datasets && cat scores.csv` in one session succeeds; `cd /etc` is refused with
the existing message; output appears before the job settles; deleting a project removes its
sessions.

### T08.4 — Hardening and verification

| Change | Reuse | Gap |
|---|---|---|
| Decide and enforce execution concurrency (raise worker count or explicitly document serialisation) | `ThreadPoolExecutor`, queue caps | C-4 |
| Fix usage measurement (read `ru_maxrss` from the child or drop the field); base anything new on wall clock until then | `bootstrap.py` usage block | C-8 |
| Persist terminal command history server-side if the product wants it (new column, existing session table) | session table | client-only history |
| Extend `tests-terminal.php` with a timeout-ceiling case, a drift check and a serialisation case | existing suite | C-2, C-1, C-4 |

Acceptance: the suite covers the 60 s ceiling and file drift; a stated concurrency policy is
proven by a two-owner parallel test; history survives reload if the column exists.

Dependencies: T08.2 must land before T08.3 (T08.3 assumes the reviewed `terminal.py` and
`bootstrap.py` are the ones running). T08.4 depends on both.

---

## F. Open decisions (only these genuinely need approval)

1. **Deploy the repository runner to production in T08.2, or keep the server copy as the source
   of truth and commit it back to the repository?** Both close C-1; they differ in which side
   becomes authoritative. Recommend deploying the repository version and committing the
   deployed `cd` work separately, because the repo version carries the timeout fix.
2. **Is serialised execution (one worker) an accepted product behaviour for now?** The plans
   advertise 4 concurrent runs for Pro. Keeping one worker is the safe choice and needs only a
   copy change; raising it changes host load and needs a capacity decision.
3. **Should terminal command history be persisted server-side, or is per-tab history enough?**
   The brief lists command history as a capability; today it is browser-only.

Nothing else in the brief is blocked on a decision; the remaining gaps can be resolved from the
existing architecture.

---

## G. Skills actually read and invoked (honest inventory)

Installed and read in this session: `investigate-first`, `code-architect`, `verify-and-stop`,
`noventix-rtk-usage`, `code-quality`, `code-review`, `qa-specialist`.
Their instructions shaped this audit: evidence before conclusions, reuse before new components,
severity-ranked findings with proof, no code edits, stop at the requested boundary.

**Not installed — no such skill exists in the inventory**, so nothing was invoked and nothing is
claimed: security audit / threat modeling, secure sandboxing / container isolation, backend
architecture, API design, PHP-specific, Docker-specific, filesystem-security, general testing.
The security section above was produced from the code and runtime evidence directly.

RTK was not used: it is optional and manual here, and the brief forbids `rtk init`, hook
installation, settings changes and aggressive read modes. `/noqte-token-helper` was not run.

---

## H. Checks actually performed

| Check | Result |
|---|---|
| `systemctl is-active noventix-runner`, `ss -ltnp` | active; loopback only |
| `GET /health` through the PHP helper with the pool env | python 3.12.16, full package map, `isolation: gvisor` |
| One live job via `ws_runner()` (owner 999999, no app DB write) | `succeeded`, exit 0, `/workspace`, minimal env |
| One live job with Pro limits and `sleep(35)` | `timeout`, exit −9, 27.5 s |
| `docker info` runtimes / cgroup version | `runsc` present, cgroup 2 |
| Direct `--runtime=runsc` container | `4.19.0-gvisor` kernel, uid 65532, only `lo` |
| md5 of six runner files, repo vs live | three differ |
| `git log -S"'cd'"` on `terminal.py` | no commit ever contained it |
| Read: `src/workspace.php`, `src/workspace_terminal.php`, `src/entitlements.php`,
  `src/data.php`, `src/workspace_views.php`, `public/assets/workspace.js`,
  `services/python-runner/{server,bootstrap,policy,terminal}.py`, `Dockerfile`,
  `database/migrations/011_*`, `tests-terminal.php`, `tests-terminal-ui.php`,
  nginx runner site, php-fpm pool env (values not printed) | — |

**Not run:** `php tools/tests/tests-terminal.php` (it seeds a docroot and drives php-fpm; it is a
state-changing suite that belongs to a verification step, not to an audit), the MySQL variant of
the migrations, and any browser-based check.

---

## I. Recommended order

1. T08.2 — close C-1/C-2/C-3 (deploy reviewed runner, re-pin image, drift assertion).
2. T08.3 — `cwd` persistence, streaming, session purge.
3. T08.4 — concurrency policy, usage metering, suite extension.

No production code, schema, migration or dependency was modified by this audit.
