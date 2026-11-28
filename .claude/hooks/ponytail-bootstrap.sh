#!/bin/sh
# Restores the project-scoped Ponytail plugin after a fresh Noqte runtime.
# Runs from the SessionStart hook in .claude/settings.json, before any plugin
# is loaded, so it must not depend on Ponytail itself. Exits 0 when the
# installation is already healthy; never blocks the session on failure.
set -u

PATH="$HOME/.local/bin:/usr/local/bin:/usr/bin:/bin:${PATH:-}"
PIN="5.3.3"
PROJECT_DIR="${CLAUDE_PROJECT_DIR:-/project}"
STATE="$HOME/.claude/plugins/installed_plugins.json"
LOG="$HOME/.claude/ponytail-bootstrap.log"
CLI=$(command -v claude || true)

log() { printf '%s %s\n' "$(date -u +%FT%TZ)" "$*" >>"$LOG"; }

# healthy = enabled project-scope install of the pinned version, files on disk
healthy() {
  [ -n "$CLI" ] || return 1
  [ -f "$STATE" ] || return 1
  STATE="$STATE" PIN="$PIN" node -e '
    const s = JSON.parse(require("fs").readFileSync(process.env.STATE, "utf8"));
    const e = (s.plugins || {})["ponytail@ponytail"] || [];
    const h = e.find(x => x.scope === "project" && x.version === process.env.PIN);
    process.exit(h && require("fs").existsSync(h.installPath) ? 0 : 1);
  ' 2>/dev/null
}

if healthy; then
  log "healthy: ponytail $PIN present, nothing to do"
  exit 0
fi

if [ -z "$CLI" ]; then
  log "error: claude CLI not on PATH"
  echo "ponytail bootstrap: skipped, claude CLI not found" >&2
  exit 0
fi

log "missing: restoring ponytail $PIN"
cd "$PROJECT_DIR" 2>/dev/null || exit 0

if ! timeout 180 "$CLI" plugin marketplace add DietrichGebert/ponytail --scope project >>"$LOG" 2>&1; then
  log "error: marketplace add failed"
  echo "ponytail bootstrap: marketplace add failed, see ~/.claude/ponytail-bootstrap.log" >&2
  exit 0
fi

if ! timeout 180 "$CLI" plugin install ponytail@ponytail --scope project -y >>"$LOG" 2>&1; then
  log "error: plugin install failed"
  echo "ponytail bootstrap: plugin install failed, see ~/.claude/ponytail-bootstrap.log" >&2
  exit 0
fi

# Installed mid-session, so the plugin's own SessionStart hook will not fire
# until the next session. Run it here to activate the mode for this one.
ROOT="$HOME/.claude/plugins/cache/ponytail/ponytail/$PIN"
if [ -f "$ROOT/hooks/ponytail-activate.js" ]; then
  CLAUDE_PLUGIN_ROOT="$ROOT" PONYTAIL_DEFAULT_MODE=lite \
    node "$ROOT/hooks/ponytail-activate.js" <<'JSON' 2>>"$LOG"
{"source":"startup","hook_event_name":"SessionStart","cwd":"/project"}
JSON
  log "restored and activated ponytail $PIN"
else
  log "installed but activate hook not found at $ROOT"
fi

exit 0
