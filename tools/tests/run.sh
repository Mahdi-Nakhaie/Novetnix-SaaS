#!/bin/bash
# Runs the workspace test suites on the server.
#
#   tools/tests/run.sh                       every suite
#   tools/tests/run.sh state-sync payload    selected suites by name
#
# Every PHP suite gets a fresh throwaway SQLite database built from the deployed
# schema, so a run never touches the site's own data. The terminal suites need a
# loopback endpoint and the runtime credentials; those are read from an env file
# whose path the caller supplies (NV_RUNNER_ENV) and never echoed. Without it
# the terminal suites are skipped rather than failed for the wrong reason.
#
# Exit status is 0 only when every suite that ran passed.

set -u
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
TESTS="$ROOT/tools/tests"
WORK=${WORK_DIR:-/tmp/nv-workspace-tests}
PORT=${TEST_PORT:-8089}
PHP=${PHP_BIN:-/usr/bin/php}
FAILED=0
PASSED=0
SELECTED="${*:-}"

say() { printf '%s\n' "$*"; }

# A suite passes when its own exit status is 0. Output goes to a file first so
# a pipe's status can never be mistaken for the suite's.
run_suite() {
    local name="$1" script="$2" user="${3:-}"
    shift 3
    if [ ! -f "$script" ]; then say "  SKIP $name — $script not found"; return; fi
    printf '\n== %s\n' "$name"
    local log="$WORK/$name.log"
    # Everything before -- is a VAR=value for env(1); everything after is an
    # argument for the script. Mixing them would hand "cases" to env.
    local -a assigns=() script_args=()
    local seen_sep=0 pair
    for pair in "$@"; do
        if [ "$pair" = "--" ]; then seen_sep=1; continue; fi
        if [ "$seen_sep" -eq 0 ]; then assigns+=("$pair"); else script_args+=("$pair"); fi
    done
    # No privilege switch: sudo resets the environment, which is exactly where
    # the runtime credentials live, and the suite must run as the same user
    # that owns the session files it reads.
    ( cd "$WORK" && env APP_ROOT="$ROOT" "${assigns[@]}" "$PHP" -d display_errors=1 "$script" "${script_args[@]}" ) >"$log" 2>&1
    local status=$?
    tail -n 40 "$log"
    if [ "$status" -eq 0 ] && ! grep -qx ' \?SOME SUITES FAILED' "$log"; then
        PASSED=$((PASSED+1))
    else
        FAILED=$((FAILED+1)); say "  FAILED: $name (exit $status)"
    fi
}

wanted() {
    [ -z "$SELECTED" ] && return 0
    local needle
    for needle in $SELECTED; do [ "$needle" = "$1" ] && return 0; done
    return 1
}

fresh_db() {
    rm -rf "$1"; mkdir -p "$1"
    sqlite3 "$1/db.sqlite" < "$ROOT/database/schema.sqlite.sql"
    # The base schema has never carried the later additions; a fresh database is
    # built the same way production was, by applying the migrations in order, so
    # the integrity suite tests the real end state instead of a fixture gap.
    # A few migrations add a column the base schema already declares, and SQLite
    # reports that as a duplicate; it is the expected no-op, not a broken file,
    # so only that message is tolerated and anything else fails the build.
    local migration out
    for migration in $(ls "$ROOT"/database/migrations/*.sqlite.sql | sort); do
        out=$(sqlite3 "$1/db.sqlite" < "$migration" 2>&1) && continue
        if printf '%s\n' "$out" | grep -qvE 'duplicate column name|already exists'; then
            printf '  migration %s: %s\n' "$(basename "$migration")" "$out" >&2
            return 1
        fi
    done
}

mkdir -p "$WORK"

# name | file | env variable carrying its database path
db_suites=(
    "entitlements|tests-entitlements.php|ENT_DB"
    "entitlements-required|tests-entitlements-required.php|SIX_DB"
    "plan-changes|tests-plan-changes.php|PLAN_DB"
    "plan-display|tests-plan-display.php|PLAN_DISPLAY_DB"
    "subscription-consolidation|tests-subscription-consolidation.php|CONSOLIDATE_DB"
    "subscription-ui|tests-subscription-ui.php|SUB_UI_DB"
    "courses-page|tests-courses-page.php|COURSES_DB"
    "courses-catalog|tests-courses-catalog.php|COURSES_CATALOG_DB"
    "projects-catalog|tests-projects-catalog.php|PROJECTS_CATALOG_DB"
    "learners-page|tests-learners-page.php|LEARNERS_DB"
    "landing-sections|tests-landing-sections.php|LANDING_DB"
    "help-center|tests-help-center.php|HELP_DB"
    "panel-subscription|tests-panel-subscription.php|PANEL_SUB_DB"
    "cart-checkout|tests-cart-checkout.php|CART_DB"
    "ai-curriculum|tests-ai-curriculum.php|AI_CURRICULUM_DB"
    "community-page|tests-community-page.php|COMMUNITY_DB"
    "community-feed|tests-community-feed.php|COMMUNITY_FEED_DB"
    "community-post|tests-community-post.php|COMMUNITY_THREAD_DB"
    "community-profile|tests-community-profile.php|PROFILE_DB"
    "community-compose|tests-community-compose.php|COMPOSE_DB"
    "course-page|tests-course-page.php|COURSE_PAGE_DB"
    "integration-fixes|tests-integration-fixes.php|FIXES_DB"
    "datasets|tests-datasets.php|DATASETS_DB"
    "usage|tests-usage.php|USAGE_DB"
    "state-sync|tests-state-sync.php|STATE_DB"
    "workspace-payload|tests-workspace-payload.php|PAYLOAD_DB"
    "exam|tests-exam.php|EXAM_DB"
    "panel-projects|tests-panel-projects.php|PANEL_PROJECTS_DB"
    "panel-messages|tests-panel-messages.php|PANEL_MESSAGES_DB"
    "data-integrity|tests-data-integrity.php|DATA_DB"
    "project-library|tests-project-library.php|LIBRARY_DB"
    "workspace-lifecycle|tests-workspace-lifecycle.php|LIFECYCLE_DB"
    "project-productivity|tests-project-productivity.php|PRODUCTIVITY_DB"
    "workspace-versions|tests-workspace-versions.php|VERSIONS_DB"
    "workspace-commits|tests-workspace-commits.php|COMMITS_DB"
    "workspace-history|tests-workspace-history.php|HISTORY_DB"
    "workspace-compare|tests-workspace-compare.php|COMPARE_DB"
    "workspace-restore|tests-workspace-restore.php|RESTORE_DB"
    "editor-capabilities|tests-editor-capabilities.php|EDITOR_DB"
    "workspace-ide|tests-workspace-ide.php|IDE_DB"
    "workspace-foundation|tests-workspace-foundation.php|FOUNDATION_DB"
    "workspace-explorer|tests-workspace-explorer.php|EXPLORER_DB"
    "support|tests-support-tickets.php|SUPPORT_DB"
    "support-ui|tests-support-ui.php|SUPPORT_UI_DB"
    "admin-auth|tests-admin-auth.php|ADMIN_DB"
    "admin-panel|tests-admin-panel.php|ADMIN_DB"
    "analytics|tests-analytics.php|ANALYTICS_DB"
    "admin-users|tests-admin-users.php|USERS_DB"
    "admin-finance|tests-admin-finance.php|FINANCE_DB"
    "finance-ranges|tests-finance-ranges.php|FINANCE_RANGE_DB"
    "admin-support|tests-admin-support.php|SUPPORT_ADMIN_DB"
    "admin-export|tests-admin-export.php|ADMIN_EXPORT_DB"
    "admin-ui-polish|tests-admin-ui-polish.php|ADMIN_UI_DB"
    "admin-help-messages|tests-admin-help-messages.php|ADMIN_HELP_DB"
    "darycheh|tests-darycheh.php|DARYCHEH_DB"
    "darycheh-render|tests-darycheh-render.php|DARYCHEH_DB"
    "darycheh-content|tests-darycheh-content.php|"
    # The gamification event engine: contract, idempotency, processing,
    # rollback and the four-process duplicate race.
    "gamification-events|tests-gamification-events.php|GMEV_DB"
    # The XP domain and the unlimited level curve built on that engine.
    "xp|tests-xp.php|XP_DB"
    # The centralized logger, the correlation chain and the event engine's
    # failure visibility.
    "observability|tests-observability.php|OBS_DB"
    # Badges and medals: definitions, the evaluator, idempotency, concurrency
    # and the read model.
    "badges|tests-badges.php|BADGES_DB"
    # Badge tiers, the medal module, the approved catalog and the migration
    # upgrade from the pre-tier shape.
    "tiers-medals|tests-tiers-medals.php|TM_DB"
    # The NEXA wallet: append-only ledger, derived balance, no negative
    # balance, idempotency, authorization, concurrency and the read boundary.
    "nexa|tests-nexa.php|NEXA_DB"
    # The gamification UI: overview, earned-only badge artwork, medal, wallet,
    # preserved achievement surface, assets, routes and stylesheet contracts.
    "gamification-ui|tests-gamification-ui.php|GMUI_DB"
    # Featured specialist badges on the public profile: the additive column,
    # earned-only selection, ordering and the request boundary.
    "badge-selection|tests-badge-selection.php|BADSEL_DB"
    # The proposed automatic medal evaluation: proposal shape, scoring,
    # thresholds and the guarantee that nothing is written or active.
    "medal-proposal|tests-medal-proposal.php|MEDPROP_DB"
    # The automatic Skill Medal engine: shipped-off gate, policy validation,
    # verified evidence, scoring, one-step promotion, domain adapters and
    # the promotion notification reads.
    "medal-engine|tests-medal-engine.php|MEDAL_ENGINE_DB"
)
for entry in "${db_suites[@]}"; do
    IFS='|' read -r name file var <<<"$entry"
    wanted "$name" || continue
    if [ -z "$var" ]; then
        # A suite that reads definitions only: no database, no seeding.
        run_suite "$name" "$TESTS/$file" ""
        continue
    fi
    if ! fresh_db "$WORK/$name"; then say "  FAILED: cannot create database for $name"; FAILED=$((FAILED+1)); continue; fi
    run_suite "$name" "$TESTS/$file" "" "$var=$WORK/$name/db.sqlite"
done

# The live dataset check talks to the real Hub, so it is opt-in: it needs the
# internet and spends the anonymous Hub quota. Its database and dataset store
# are throwaway, and it removes both when it finishes.
if [ "${NV_LIVE_HUB:-0}" = "1" ] && wanted datasets-live; then
    run_suite datasets-live "$TESTS/live-datasets.php" "" "LIVE_DATASETS_DB=$WORK/datasets-live/db.sqlite"
fi

# The Support Center end to end: a real server on a loopback port, its own
# database and sessions, and requests that go through public/index.php.
if wanted support-http; then
    run_suite support-http "$TESTS/tests-support-http.php" ""
fi

# The admin panel end to end: bootstrap, login with all three credentials, the
# independent admin session, route protection, logout, CSRF, throttling and the
# student-side regression, all through public/index.php on a loopback port.
if wanted admin-http; then
    run_suite admin-http "$TESTS/tests-admin-http.php" ""
fi

# The panel shell end to end: the owner's route from /admin, the dashboard and
# its JSON payload, the reserved routes, the account page, logout from inside,
# the student isolation and the public pages that must not regress.
if wanted admin-panel-http; then
    run_suite admin-panel-http "$TESTS/tests-admin-panel-http.php" ""
fi

# The analytics module end to end: the owner-only pages, the JSON payloads,
# the numbers checked against the seeded rows, invalid input, and the student
# isolation, all through public/index.php on a loopback port.
if wanted analytics-http; then
    run_suite analytics-http "$TESTS/tests-analytics-http.php" ""
fi

# The users module end to end: the owner-only list and detail pages, the
# filters applied in SQL, suspension and reactivation with their audit rows,
# the student-side block, and the paths that must stay closed.
if wanted admin-users-http; then
    run_suite admin-users-http "$TESTS/tests-admin-users-http.php" ""
fi

# The finance module end to end: the owner-only dashboard, transactions and
# subscriptions, the CSV exports, the manual renewal with its audit row, and
# the payment-integrity rules that keep the panel read-only over money.
if wanted admin-finance-http; then
    run_suite admin-finance-http "$TESTS/tests-admin-finance-http.php" ""
fi

# The support module end to end: the owner-only queue and ticket, the reply and
# the status change read back through the learner's own API, attachment access,
# and the rest of the panel.
if wanted admin-support-http; then
    run_suite admin-support-http "$TESTS/tests-admin-support-http.php" ""
fi

# The CSV downloads end to end: owner-only access, the filtered rows, the UTF-8
# file, formula neutralisation, and the suspension reason shown to the learner.
if wanted admin-export-http; then
    run_suite admin-export-http "$TESTS/tests-admin-export-http.php" ""
fi

# The community module end to end: the owner-only list, its filters, the detail
# page, the owner's own post and reply, hide/delete/restore with their public
# consequences, comment moderation, CSRF, IDOR and the audit trail.
if wanted admin-community-http; then
    run_suite admin-community-http "$TESTS/tests-admin-community-http.php" ""
fi

if wanted community-moderation-http; then
    run_suite community-moderation-http "$TESTS/tests-community-moderation-http.php" ""
fi

# The whole community epic end to end: the twelve user flows, the feed ranking,
# the security checks and the integration points between the modules.
if wanted community-e2e-http; then
    run_suite community-e2e-http "$TESTS/tests-community-e2e-http.php" ""
fi

# The support pages' script is driven against the markup the server renders,
# with a requested-fetch double and no browser.
if wanted support-script; then
    if command -v node >/dev/null 2>&1; then
        printf '\n== support-script\n'
        if node "$TESTS/tests-support-ui.js"; then PASSED=$((PASSED+1)); else FAILED=$((FAILED+1)); say "  FAILED: support-script"; fi
    else
        say "  SKIP support-script — no JavaScript engine on this host."
    fi
fi

if wanted restore-ui; then
    run_suite restore-ui "$TESTS/tests-restore-ui.php" ""
fi

# The width audit reads the shipped stylesheets and resolves the cascade at each
# viewport the brief lists. It needs no database and no browser.
if wanted responsive; then
    run_suite responsive "$TESTS/tests-responsive-audit.php" ""
fi

# The workbench shell acceptance checks: the rail, the toolbar groups, the type
# scale and the spacing ramp, read from the deployed CSS and the rendered page
# at the widths T1 names.
if wanted workspace-shell; then
    run_suite workspace-shell "$TESTS/tests-workspace-shell.php" ""
fi

# The workspace's own responsive contract: the same cascade reader, applied to
# workspace.css at the nine widths the redesign brief names, plus the markup
# hooks the dock, the library and the problems panel are driven through.
if wanted workspace-responsive; then
    run_suite workspace-responsive "$TESTS/tests-workspace-responsive.php" ""
fi

# The workspace app's asset loader: the deployed manifest has to name files that
# are actually there, and every broken-manifest case has to be refused instead of
# linked into a page. No database, no browser.
if wanted workspace-assets; then
    run_suite workspace-assets "$TESTS/tests-workspace-assets.php" ""
fi

# The exclusive-FAQ behaviour is a plain unit test of the shipped script, run
# where a JavaScript engine exists. It never opens a browser.
if wanted courses-faq; then
    if command -v node >/dev/null 2>&1; then
        printf '\n== courses-faq\n'
        if node "$TESTS/tests-courses-faq.js"; then PASSED=$((PASSED+1)); else FAILED=$((FAILED+1)); say "  FAILED: courses-faq"; fi
    else
        say "  SKIP courses-faq — no JavaScript engine on this host."
    fi
fi

# The library's filtering, mobile sheet and save contract are also a plain unit
# test of the shipped script: the real markup, a DOM double, no browser.
if wanted library-ui; then
    if command -v node >/dev/null 2>&1; then
        printf '\n== library-ui\n'
        if node "$TESTS/tests-library-ui.js"; then PASSED=$((PASSED+1)); else FAILED=$((FAILED+1)); say "  FAILED: library-ui"; fi
    else
        say "  SKIP library-ui — no JavaScript engine on this host."
    fi
fi

# The challenges page has the same kind of test: the filter row and the
# plan-limit dialog are driven against the real rendered markup.
if wanted challenges-ui; then
    if command -v node >/dev/null 2>&1; then
        printf '\n== challenges-ui\n'
        if node "$TESTS/tests-challenges-ui.js"; then PASSED=$((PASSED+1)); else FAILED=$((FAILED+1)); say "  FAILED: challenges-ui"; fi
    else
        say "  SKIP challenges-ui — no JavaScript engine on this host."
    fi
fi

# The project organisation page has the same kind of test: the real rendered
# hub is driven against productivity.js, which only removes page reloads.
if wanted productivity-ui; then
    if command -v node >/dev/null 2>&1; then
        printf '\n== productivity-ui\n'
        if node "$TESTS/tests-productivity-ui.js"; then PASSED=$((PASSED+1)); else FAILED=$((FAILED+1)); say "  FAILED: productivity-ui"; fi
    else
        say "  SKIP productivity-ui — no JavaScript engine on this host."
    fi
fi

# The versioning experience is driven end to end against the markup the server
# renders: history tabs, commit rows, commit details, the comparison bar, the
# file diff and the plan lock. No browser is opened.
if wanted versions-ui; then
    if command -v node >/dev/null 2>&1; then
        printf '\n== versions-ui\n'
        if node "$TESTS/tests-workspace-versions-ui.js"; then PASSED=$((PASSED+1)); else FAILED=$((FAILED+1)); say "  FAILED: versions-ui"; fi
    else
        say "  SKIP versions-ui — no JavaScript engine on this host."
    fi
fi

# --- terminal suites ------------------------------------------------------
TERM_ROOT=/tmp/noventix-terminal-test
TERM_SERVER=""
stop_server() {
    if [ -n "$TERM_SERVER" ]; then
        # Killing sudo alone leaves the php process it started behind, so the
        # port and the process are both cleared by pattern as well.
        pkill -f "php -S 127.0.0.1:$PORT" 2>/dev/null
        kill "$TERM_SERVER" 2>/dev/null
        wait "$TERM_SERVER" 2>/dev/null
        TERM_SERVER=""
        say "  (test server stopped)"
    fi
}
trap stop_server EXIT INT TERM

# The runtime credentials are read from the same place php-fpm reads them, or
# from a file named by NV_RUNNER_ENV. Values are only ever put into this
# script's environment: they are never echoed, logged or passed as arguments,
# which is why `env -` and process listings cannot expose them.
load_runner_env() {
    if [ -n "${NV_RUNNER_ENV:-}" ] && [ -r "${NV_RUNNER_ENV}" ]; then
        set -a
        # shellcheck disable=SC1090
        . "$NV_RUNNER_ENV"
        set +a
    fi
    local pool="${FPM_POOL_CONF:-/etc/php/8.2/fpm/pool.d/www.conf}"
    if [ -z "${PYTHON_RUNNER_URL:-}" ] && [ -r "$pool" ]; then
        PYTHON_RUNNER_URL=$(sed -n 's/.*env\[PYTHON_RUNNER_URL\][[:space:]]*=[[:space:]]*//p' "$pool" | head -n1)
        PYTHON_RUNNER_TOKEN=$(sed -n 's/.*env\[PYTHON_RUNNER_TOKEN\][[:space:]]*=[[:space:]]*//p' "$pool" | head -n1)
        export PYTHON_RUNNER_URL PYTHON_RUNNER_TOKEN
    fi
    [ -n "${PYTHON_RUNNER_URL:-}" ] && [ -n "${PYTHON_RUNNER_TOKEN:-}" ]
}

if wanted terminal || wanted terminal-ui || wanted terminal-security || wanted help || wanted notebook || wanted concurrency || wanted charts; then
    load_runner_env || true
    if [ -z "${PYTHON_RUNNER_URL:-}" ] || [ -z "${PYTHON_RUNNER_TOKEN:-}" ]; then
        say "  SKIP terminal suites — the runtime endpoint is not configured."
        say "       Set NV_RUNNER_ENV to a readable file defining PYTHON_RUNNER_URL"
        say "       and PYTHON_RUNNER_TOKEN, or point FPM_POOL_CONF at the pool file."
    else
        say "\n== terminal (seed)"
        ( cd "$WORK" && env APP_ROOT="$ROOT" "$PHP" "$TESTS/tests-terminal.php" seed ) 2>&1 | tail -n 5
        # The credentials are already in this script's environment (see
        # load_runner_env) and reach the server only that way: never through
        # argv, where anyone on the host could read them with ps.
        # More than one worker, so "two reconnects at the same moment" really
        # reaches the app as two concurrent requests instead of a serialized
        # queue that would hide a race in the session service.
        PHP_CLI_SERVER_WORKERS=4 "$PHP" -S "127.0.0.1:$PORT" -t "$TERM_ROOT/public" >"$WORK/server.log" 2>&1 &
        TERM_SERVER=$!
        sleep 2
        if wanted terminal; then
            run_suite terminal "$TESTS/tests-terminal.php" "" "TEST_PORT=$PORT" -- cases
        fi
        if wanted terminal-ui; then
            run_suite terminal-ui "$TESTS/tests-terminal-ui.php" "" "TEST_PORT=$PORT"
        fi
        # The security suite seeds its own database and document root: one of
        # its cases points the terminal at a runner that is not there, and that
        # switch must not be reachable from the suites above.
        if wanted terminal-security; then
            say "\n== terminal-security (seed)"
            ( cd "$WORK" && env APP_ROOT="$ROOT" "$PHP" "$TESTS/tests-terminal-security.php" seed ) 2>&1 | tail -n 5
            SEC_PORT=$((PORT+1))
            "$PHP" -S "127.0.0.1:$SEC_PORT" -t /tmp/noventix-terminal-security/public >"$WORK/server-security.log" 2>&1 &
            SEC_SERVER=$!
            sleep 2
            run_suite terminal-security "$TESTS/tests-terminal-security.php" "" "TEST_PORT=$SEC_PORT" -- cases
            kill "$SEC_SERVER" 2>/dev/null
            wait "$SEC_SERVER" 2>/dev/null
        fi
        # The Help Center is served by the same app and shares the seeded
        # accounts, but it needs no runtime credentials of its own.
        if wanted help; then
            run_suite help "$TESTS/tests-help.php" "" "TEST_PORT=$PORT"
        fi
        # Charts are proved against the real runner: real matplotlib and
        # seaborn code, real PNGs read back, and the negative cases.
        if wanted charts; then
            if fresh_db "$WORK/charts"; then
                run_suite charts "$TESTS/tests-charts.php" "" "CHARTS_DB=$WORK/charts/db.sqlite"
            else say "  FAILED: cannot create database for charts"; FAILED=$((FAILED+1)); fi
        fi
        # The notebook suite: its document rules run against a fresh database
        # and its kernel cases run real cells through the same runner, so
        # "a variable survives between cells" is proved against the runner
        # rather than simulated in the page.
        if wanted notebook; then
            if fresh_db "$WORK/notebook"; then
                run_suite notebook "$TESTS/tests-notebook.php" "" "NOTEBOOK_DB=$WORK/notebook/db.sqlite"
            else say "  FAILED: cannot create database for notebook"; FAILED=$((FAILED+1)); fi
        fi
        # The capacity suite seeds its own database and starts last: it measures
        # wall time with real jobs, so it must not share a run with the others.
        if wanted concurrency; then
            run_suite concurrency "$TESTS/tests-concurrency.php" "" "TEST_PORT=$PORT"
        fi
        stop_server
    fi
fi

# The notebook surface is driven against the shipped script with a DOM double:
# rendering, run order, autosave and escaping, with no browser.
# The IDE shell is driven against the rendered markup: the rail, the sidebar
# views, the dock, the context menu, the dialogs and the terminal tabs. The
# real markup and the shipped script, no browser.
if wanted workspace-ide-ui; then
    if command -v node >/dev/null 2>&1; then
        printf '\n== workspace-ide-ui\n'
        if node "$TESTS/tests-workspace-ide-ui.js"; then PASSED=$((PASSED+1)); else FAILED=$((FAILED+1)); say "  FAILED: workspace-ide-ui"; fi
    else
        say "  SKIP workspace-ide-ui — no JavaScript engine on this host."
    fi
fi

if wanted notebook-ui; then
    if command -v node >/dev/null 2>&1; then
        printf '\n== notebook-ui\n'
        if node "$TESTS/tests-notebook-ui.js"; then PASSED=$((PASSED+1)); else FAILED=$((FAILED+1)); say "  FAILED: notebook-ui"; fi
    else
        say "  SKIP notebook-ui — no JavaScript engine on this host."
    fi
fi

# Notebooks. The document cases need only a database; the kernel cases run real
# cells, so they are skipped with a visible reason when the runner endpoint is
# not configured. The credentials arrive through load_runner_env, never argv.
if wanted notebook; then
    load_runner_env || true
    if ! fresh_db "$WORK/notebook"; then say "  FAILED: cannot create database for notebook"; FAILED=$((FAILED+1)); else
        run_suite notebook "$TESTS/tests-notebook.php" "" "NOTEBOOK_DB=$WORK/notebook/db.sqlite"
    fi
fi

printf '\n----------------------------------------\n'
printf 'suites passed: %d, failed: %d\n' "$PASSED" "$FAILED"
if [ "$FAILED" -eq 0 ]; then say "ALL SUITES PASSED"; else say "SOME SUITES FAILED"; fi
exit "$([ "$FAILED" -eq 0 ] && echo 0 || echo 1)"
