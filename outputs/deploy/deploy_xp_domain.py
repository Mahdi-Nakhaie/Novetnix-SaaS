#!/usr/bin/env python3
"""Deploy the XP domain and the level curve (task 03).

The procedure is the project's own — tarball, consistent SQLite backup, install,
php -l, reload php8.2-fpm, smoke — with two safeguards learned from the first
attempt, which took the site down:

  1. **Dry run before install.** The staged tree is loaded against a *copy* of
     the production database first. The base schema and the migrations are
     applied there exactly as db() would apply them, and a few domain calls are
     made. If anything throws, nothing is installed and production is never
     touched.
  2. **Automatic rollback.** If the smoke checks fail after install, the
     previous files are restored and FPM is reloaded before the script exits
     with an error.

A failed schema is an outage, so neither check is optional.
"""

import hashlib
import json
import pathlib
import subprocess
import tarfile
import time

SERVER = 'root@62.60.191.247'
LIVE = '/var/www/noventix'
BACKUP_ROOT = '/var/backups/noventix'
ROOT = pathlib.Path(__file__).resolve().parents[2]

CHANGED = [
    'src/levels.php',
    'src/xp.php',
    'src/gamification_events.php',
    'src/gamification_engine.php',
    'src/gamification.php',
    'src/skill_profile.php',
    'src/exam.php',
    'src/learning_projects.php',
    'src/datasets.php',
    'src/darycheh.php',
    'src/community_post.php',
    'src/community_compose.php',
    'src/router.php',
    'src/app.php',
    'database/connection.php',
    'database/schema.sqlite.sql',
    'database/schema.mysql.sql',
    'database/migrations/037_xp_ledger_widen.sqlite.sql',
    'database/migrations/037_xp_ledger_widen.mysql.sql',
    'database/migrations/038_xp_rules_and_levels.sqlite.sql',
    'database/migrations/038_xp_rules_and_levels.mysql.sql',
    'tools/gamification_xp.php',
    'tools/tests/tests-xp.php',
    'tools/tests/tests-gamification-events.php',
    'tools/tests/run.sh',
    'tools/test_core_schema.py',
    'docs/gamification/README.md',
    'docs/gamification/gamification-implementation-roadmap.md',
    'docs/gamification/gamification-xp-system.md',
    'docs/gamification/gamification-level-progression.md',
    'docs/gamification/gamification-xp-reward-rules.md',
    'docs/gamification/gamification-xp-event-integration.md',
]
PHP_FILES = [name for name in CHANGED if name.endswith('.php')]

PROBE = r'''<?php
declare(strict_types=1);
// Loads the staged tree against a copy of the production database and makes the
// calls a real request would make. Any throw here means the deploy would have
// been an outage.
require getenv('APP_ROOT').'/src/app.php';
$columns=array_column(q('PRAGMA table_info(xp_transactions)')->fetchAll(),'name');
foreach (['event_id','rule_id','rule_version','formula_version','reversal_of'] as $needed) {
    if (!in_array($needed,$columns,true)) { fwrite(STDERR,"missing column $needed\n"); exit(1); }
}
foreach (['gamification_config','reward_rules','xp_level_history'] as $table) {
    if (!q("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=?",[$table])->fetchColumn()) { fwrite(STDERR,"missing table $table\n"); exit(1); }
}
$userId=(int)q('SELECT id FROM users ORDER BY id ASC LIMIT 1')->fetchColumn();
$before=xp_total($userId);
$summary=xp_summary($userId);
if (xp_level_for(16000)['level']!==10 || xp_level_for(16000)['next']!==19500) { fwrite(STDERR,"curve mismatch\n"); exit(1); }
if (xp_total($userId)!==$before) { fwrite(STDERR,"total moved\n"); exit(1); }
echo json_encode(['columns'=>$columns,'ledger'=>$before,'level'=>$summary['level'],'rules_enabled'=>$summary['rules_enabled'],'next'=>$summary['next']]),PHP_EOL;
'''


def local(command, timeout=180):
    result = subprocess.run(command, shell=True, capture_output=True, text=True, timeout=timeout)
    if result.returncode != 0:
        raise SystemExit('failed: %s\n%s\n%s' % (command, result.stdout, result.stderr))
    return result


def remote(script, timeout=300, check=True):
    result = subprocess.run(['ssh', '-p', '22', SERVER, script], capture_output=True, text=True, timeout=timeout)
    if check and result.returncode != 0:
        raise SystemExit('remote failed:\n%s\n%s\n%s' % (script[:500], result.stdout, result.stderr))
    return result


def rollback(stage):
    restore = (
        'set -e; cd %s; '
        'for f in %s; do if [ -f "%s/previous/$f" ]; then install -m 0644 "%s/previous/$f" "$f"; else rm -f "$f"; fi; done; '
        'systemctl reload php8.2-fpm.service; echo rolled-back'
        % (LIVE, ' '.join(CHANGED), stage, stage)
    )
    return remote(restore, check=False)


def main():
    stamp = time.strftime('%Y%m%d-%H%M%S')
    stage = '%s/xp-domain-%s' % (BACKUP_ROOT, stamp)

    missing = [name for name in CHANGED if not (ROOT / name).is_file()]
    if missing:
        raise SystemExit('missing local files: %s' % ', '.join(missing))

    archive = pathlib.Path('/tmp/xp-domain-%s.tar.gz' % stamp)
    with tarfile.open(archive, 'w:gz') as bundle:
        for name in CHANGED:
            bundle.add(ROOT / name, arcname=name)
    digest = hashlib.sha256(archive.read_bytes()).hexdigest()
    local('scp -q %s %s:%s.tar.gz' % (archive, SERVER, stage))

    # Backup and stage only. Nothing in the live tree is touched yet.
    remote(
        'set -e; mkdir -p %s; '
        'sqlite3 %s/storage/noventix.sqlite ".backup \'%s/noventix.sqlite\'"; '
        'for f in %s; do mkdir -p "%s/previous/$(dirname "$f")"; '
        'if [ -f "%s/$f" ]; then cp -p "%s/$f" "%s/previous/$f"; fi; done; '
        'tar -xzf %s.tar.gz -C %s; echo staged'
        % (stage, LIVE, stage, ' '.join(CHANGED), stage, LIVE, LIVE, stage, stage, stage)
    )

    # Dry run: the staged code against a copy of the live database. The tree is
    # a hard-link clone of the live one, so the staged files can be overlaid
    # without copying 39 MB of assets and without touching the original: install
    # writes a new inode, which breaks the link for that file only.
    probe_path = pathlib.Path('/tmp/xp-dryrun-%s.php' % stamp)
    probe_path.write_text(PROBE)
    local('scp -q %s %s:%s' % (probe_path, SERVER, stage + '/dryrun.php'))
    dry = remote(
        'set -e; rm -rf /tmp/xp-dry; cp -al %s /tmp/xp-dry; '
        'cd %s; for f in %s; do mkdir -p "/tmp/xp-dry/$(dirname "$f")"; install -m 0644 "%s/$f" "/tmp/xp-dry/$f"; done; '
        'rm -f /tmp/xp-dry/dry.sqlite; sqlite3 "%s/noventix.sqlite" ".backup \'/tmp/xp-dry/dry.sqlite\'"; '
        'APP_ROOT=/tmp/xp-dry DB_DSN=sqlite:/tmp/xp-dry/dry.sqlite php %s/dryrun.php; '
        'rm -rf /tmp/xp-dry'
        % (LIVE, stage, ' '.join(CHANGED), stage, stage, stage),
        timeout=300,
    )

    remote(
        'set -e; cd %s; for f in %s; do mkdir -p "$(dirname "$f")"; '
        'mode=0644; case "$f" in *.sh) mode=0755;; esac; '
        'install -m "$mode" "%s/$f" "$f"; done; echo installed'
        % (LIVE, ' '.join(CHANGED), stage)
    )

    remote('cd %s && for f in %s; do php -l "$f" || exit 1; done' % (LIVE, ' '.join(PHP_FILES)))
    remote('systemctl reload php8.2-fpm.service && systemctl is-active php8.2-fpm.service')

    smoke = remote(
        'set -e; cd %s; '
        'curl -s -o /dev/null -w "home %%{http_code}\\n" -H "Cache-Control: no-cache" https://noventix.ir/; '
        'curl -s -o /dev/null -w "courses %%{http_code}\\n" -H "Cache-Control: no-cache" https://noventix.ir/courses; '
        'curl -s -o /dev/null -w "login %%{http_code}\\n" -H "Cache-Control: no-cache" https://noventix.ir/login; '
        'curl -s -o /dev/null -w "projects %%{http_code}\\n" -H "Cache-Control: no-cache" https://noventix.ir/projects; '
        'curl -s -o /dev/null -w "glossary %%{http_code}\\n" -H "Cache-Control: no-cache" https://noventix.ir/glossary; '
        'curl -s -o /dev/null -w "gamification %%{http_code}\\n" -H "Cache-Control: no-cache" https://noventix.ir/dashboard/gamification; '
        'curl -s -o /dev/null -w "xp-summary %%{http_code}\\n" -H "Cache-Control: no-cache" https://noventix.ir/gamification/summary; '
        'echo "columns: $(sqlite3 storage/noventix.sqlite "select group_concat(name) from pragma_table_info(\'xp_transactions\') where name in (\'event_id\',\'rule_id\',\'rule_version\',\'formula_version\',\'reversal_of\')")"; '
        'echo "ledger: $(sqlite3 storage/noventix.sqlite "select count(*)||\' rows, \'||coalesce(sum(amount),0)||\' xp\' from xp_transactions")"; '
        'echo "config: $(sqlite3 storage/noventix.sqlite "select group_concat(skey||\'=\'||svalue) from gamification_config")"; '
        'php tools/gamification_xp.php levels --count=12'
        % LIVE,
        timeout=300,
        check=False,
    )

    body = smoke.stdout
    bad = [line for line in body.splitlines() if line.endswith(' 503')]
    if bad or 'columns:' in body and 'event_id' not in body:
        rollback(stage)
        raise SystemExit('smoke failed, rolled back:\n%s\n%s' % (body, smoke.stderr))

    print(json.dumps({
        'archive_sha256': digest,
        'stage': stage,
        'database_backup': '%s/noventix.sqlite' % stage,
        'dry_run': dry.stdout.strip(),
        'lint': 'clean',
        'smoke': body.strip().splitlines(),
    }, indent=2))


if __name__ == '__main__':
    main()
