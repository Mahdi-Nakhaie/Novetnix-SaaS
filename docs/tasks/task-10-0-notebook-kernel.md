# T10.0 — Jupyter-style notebook on a persistent Python kernel

Date: 2026-11-29. Live host: `noventix.ir` (`/var/www/noventix`, PHP 8.2,
SQLite). Runner host: `62.60.191.247`, gVisor (`runsc`), image pinned by digest.

## 1. Audit — what the runner could and could not do

Verified against the code before any change (the terminal audit in
`docs/tasks/task-08-1-terminal-audit.md` covers the same components in detail).

| Question | State before T10.0 |
|---|---|
| How Python runs | One job = one `docker run` in a fresh gVisor container, non-interactive. `bootstrap.py` writes the files, runs one entrypoint, returns one JSON document. |
| PHP ↔ runner transport | HTTPS `POST /jobs` with a bearer token, then polling `GET /jobs/{id}`. No WebSocket, no SSE anywhere in the app. |
| Sandbox | `--runtime=runsc`, `--network=none`, read-only root, uid 65532, `--cap-drop=ALL`, no-new-privileges, memory/cpu/pid limits, `/workspace` and `/tmp` on small tmpfs. |
| Limits | Per run: 25 s wall clock, plan RAM (`ram_mb`), plan CPU, 5 MiB request, fixed output ceiling. |
| Session / state | None. The container is removed when the run ends; `workspace_runs` keeps the request snapshot and the result, never the interpreter. |
| Files / artifacts | Project `files_json` is written into the container per run; artifacts come back in the same JSON document. |
| Can a process survive between cells? | **No.** Every cell would be a new container, so `x = 100` in one cell would be a `NameError` in the next. |
| Concurrency | The job worker is serial, but there is no notion of "this notebook's interpreter", so nothing could refuse a second cell while the first is running. |
| Container lifecycle | Create → run → remove inside `worker()`. No create/stop/delete API a client could drive. |

The gap is structural, not a parameter: reuse of the job path cannot give a
persistent namespace. Two options were considered.

1. **Snapshot the namespace between cells** (pickle the globals into the DB and
   reload them per cell). Rejected: it silently loses modules with C state, open
   handles, lambdas and threads, which is exactly the behaviour Jupyter users
   rely on, and it would store user objects in the application database.
2. **A second run mode in the runner: one long-lived container per notebook.**
   Chosen. The job path is untouched; kernels are added beside it and reuse the
   same image, the same hardening flags and the same bearer token.

## 2. Architecture

```
panel  ──POST /workspace/notebook-execute──►  notebook.php
                                               │  ledger + pending_json (one txn)
                                               ▼
                                       POST /kernels/{id}/execute      (runner)
                                               │
                                     ┌─────────▼──────────┐
                                     │ container (gVisor) │  kernel.py  ── NDJSON on fd 0/1
                                     └────────────────────┘
panel  ──GET /workspace/notebook-cell?token=…──► notebook.php ──GET /kernels/{id}/cell──► runner
```

- **Kernel identity** is `workspace_notebooks.kernel_id`, a UUID created with
  the notebook row. Every runner call carries `owner` (the user id); the kernel
  registry refuses a request whose owner or identifier differs. One notebook →
  one kernel; two notebooks of the same user have two different kernels; two
  users never share one.
- **`kernel.py`** (inside the container) boots the project files into the
  interpreter's namespace, then loops: read one JSON request, execute it in a
  shared globals dict, reply with one JSON line (`stdout`, `stderr`, `result`,
  `error`, `traceback`, `execution_count`, images). The protocol fds are
  duplicated before the cell runs, so `print`/`input` inside user code cannot
  read or corrupt the channel.
- **Cell time** is bounded by `signal.setitimer(ITIMER_REAL, seconds)` inside the
  kernel; the runner also has a hard read deadline (`seconds + 5`) so a kernel
  that ignores its timer cannot hold the request open.
- **Interrupt** sends `SIGINT` through `docker kill --signal=INT`. The kernel
  catches it, raises `KeyboardInterrupt` in the cell, replies and stays alive.
  If it does not answer within 5 s, the runner stops the container and reports
  `stopped`.
- **Restart** stops the container, drops the result cache and starts a fresh
  interpreter under the same identity with the project files reloaded; the
  namespace is empty, as required.
- **Capacity**: `MAX_KERNELS` (default 2) and a memory budget (default 1024 MB
  for 512 MB kernels), both overridable from the unit's environment. A kernel
  is a held reservation for its whole life; the limit answers `429 capacity`
  instead of starting a third interpreter. Idle kernels are reaped after
  `KERNEL_IDLE_SECONDS` (900) by the existing reaper thread, and every kernel
  is stopped on runner shutdown.
- **States** reported to the panel: `stopped`, `starting`, `idle`, `busy`,
  `interrupted`, `error`, plus `unavailable` when the runner refuses to talk.
  The PHP layer maps "runner says the kernel is gone" to `stopped`, so the next
  cell starts a new one on demand.

## 3. Backend (`src/notebook.php`, `src/workspace.php`)

| Endpoint | Method | Purpose |
|---|---|---|
| `workspace/notebook` | GET | document + kernel state + pending cell |
| `workspace/notebook-cell` | GET | poll one token; returns `running` or the stored output |
| `workspace/notebook-save` | POST | cells + revision; stale revision → `409 notebook_conflict` |
| `workspace/notebook-execute` | POST | validate → ensure kernel → ledger row + pending in one transaction → async execute |
| `workspace/notebook-interrupt` / `-restart` / `-shutdown` | POST | kernel controls; restart also resets `execution_count` |
| `workspace/notebook-clear` | POST | drop all outputs |

- **One cell at a time.** `pending_json` marks the cell that owns the kernel.
  A second execute while it is still `running` answers `429 cell_running`
  instead of interleaving two programs in one namespace.
- **Ownership** is proved before every call (`ws_owned`), and the notebook row
  is always looked up by `(project_id, user_id)`.
- **Quota.** Each cell writes a `workspace_usage` row (`operation='notebook'`)
  inside the same transaction as the pending marker, so a refused submission
  never charges and the plan's execution quota cannot be bypassed by running
  cells instead of full runs. The ledger is settled `done`/`failed` when the
  poll returns a final state.
- **Cleanup.** Project delete stops the kernel and removes the row
  (`nb_purge_row` / `nb_kernel_stop`, both exception-safe); archive
  (`nb_archive_stop`) stops the sandbox without deleting anything, so a restored
  project starts a fresh kernel. Every kernel call has a bounded timeout, so a
  dead runner cannot hang a request.

## 4. Frontend (`public/assets/notebook.js`, `workspace_views.php`, `workspace.css`)

The notebook is a second mode inside the existing editor (`data-ws-nb-switch`),
not a second workspace: the file editor, terminal and toolbar are unchanged and
the switch hides them while the notebook is open.

- Code and markdown cells, add/delete/move, run cell / run all / run selected
  and below, clear cell / clear all, execution numbers, per-cell status
  (`queued`, `running`, `done`, `error`), stdout/stderr/traceback/result and
  inline PNG output.
- Markdown cells render into a read-only block; editing returns to the textarea.
- Toolbar: Run Cell, Run All, Interrupt, Restart, Shutdown, Add Code, Add
  Markdown, Clear Outputs, kernel status with the execution count.
- Autosave on edit idle and on switch-away, with `revising` shown in the panel's
  status line; `409` is surfaced as a conflict and never overwrites the newer
  document. Reload restores cells and saved outputs in order.
- All text is inserted with `textContent`; no HTML from a cell is ever assigned.
- RTL and the existing tokens/classes only; no default browser controls, no
  layout change to the rest of the workspace.

## 5. Storage (`database/migrations/020_workspace_notebooks.{sqlite,mysql}.sql`)

One row per project in `workspace_notebooks`: `project_id` (PK), `user_id`,
`kernel_id`, `cells_json`, `outputs_json`, `pending_json`, `revision`,
`execution_count`, `kernel_state`, timestamps. Outputs are kept apart from
`cells_json` so an autosave can never overwrite the answer of a running cell.
Foreign keys cascade on project and user delete. The MySQL file mirrors the
SQLite one column for column (`LONGTEXT`, `VARCHAR(36)`, `DATETIME`,
InnoDB/utf8mb4), following migrations 018/019.

Runtime state is **not** persisted: after restart or shutdown the kernel starts
empty. This is the documented contract, not a missing feature.

## 6. Security

The kernel container uses the same hardening as the job container and adds
nothing weaker:

`--runtime=runsc --network=none --read-only --user=65532:65532 --cap-drop=ALL
--security-opt=no-new-privileges --pids-limit=96 --memory=512m --memory-swap=512m
--cpus=1 --cgroupns=private --ulimit=core=0:0 --ulimit=nofile=64:64`, with
`/workspace` and `/tmp` as 32 MB `noexec,nosuid,nodev` tmpfs. The image and the
container name are validated by regex, the image must be pinned by sha256 digest,
and `--pull=never` keeps a compromised tag from changing it.

Per-cell ceilings: plan seconds (≤ 60) enforced by the kernel timer and the
runner deadline, 64 KB of text per stream, 3 images of 512 KB, project RAM from
the plan; the PHP side caps stored output at 4 MiB per notebook and 60 cells,
each cell at 32 KB. No `RLIMIT_CPU` is set on a kernel (a cumulative CPU cap
would kill a healthy session); `--cpus` bounds the rate instead.

Verified on the live runner from inside a kernel: the application tree and the
runner env file are unreadable, the image is read-only, `os.getuid()` is 65532,
the network is unreachable, and the registry refuses a request whose `owner`
does not match the kernel it names.

## 7. Tests

| Suite | Command | Result |
|---|---|---|
| Runner (job path, kernel registry, protocol) | `python3 -I -m unittest discover -s services/python-runner/tests` on the runner host | 69 passed (22 of them kernel) |
| Notebook HTTP (endpoints, persistence, isolation, lifecycle, security) | `bash tools/tests/run.sh notebook` on the server | 80 passed, 0 failed, twice consecutively |
| Notebook UI (shipped `notebook.js` against a DOM double, node) | `node tools/tests/tests-notebook-ui.js` | 29 passed |
| Full project regression | `bash tools/tests/run.sh` on the server | all suites pass except `panel-projects` and `project-library`, which fail identically on an untouched baseline copy |

The notebook suite proves the brief's three mandatory cells end to end
(`100 + 200 → 300`, `Noventix`, `20000`), a function and an import surviving
across cells, two notebooks not seeing each other's names, restart clearing the
namespace, interrupt leaving the kernel usable, timeout, traceback display,
save → reload → same order, a second execute while one is running → `429`,
shutdown/delete leaving no kernel behind (`/health` kernel count equals the
baseline), and the sandbox checks above. It captures the kernel count at the
start and compares it at the end, so a leaked kernel fails the run instead of
being masked by the reaper.

## 8. Remaining limits

- Kernel runtime does not survive a runner restart; the next cell starts a new
  interpreter. Persistent runtime across restarts is explicitly out of scope.
- Two kernels by default (1024 MB budget). The budget is a unit setting, not a
  per-user entitlement; a third concurrent notebook answers `429 capacity`.
- No code-completion, no variable inspector, no streaming stdout mid-cell (the
  output arrives when the cell finishes); the protocol has the room, the UI
  does not use it.
- MySQL compatibility of migration 020 is reviewed statically: the server has
  no MySQL daemon to apply it to.
