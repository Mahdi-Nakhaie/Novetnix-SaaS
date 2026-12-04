<?php
declare(strict_types=1);

/*
 * Owner bootstrap helper for the admin panel.
 *
 * The one-time setup form at /admin/setup needs a server-side key that is never
 * written to Git, the database or a page. This tool is how an operator gets one
 * and how they check the state of the gate without opening the site.
 *
 *   php tools/admin-bootstrap.php status
 *       Prints whether an owner exists, whether the guard row is still armed,
 *       whether a usable key is configured in the environment, and how many
 *       admin sessions are live. No secret is printed.
 *
 *   php tools/admin-bootstrap.php key --write /root/noventix-bootstrap.key
 *       Generates a new 64-character key and writes it to a 0600 file. The key
 *       is never echoed; the file path and length are. Put the same value in
 *       the PHP-FPM pool as env[ADMIN_BOOTSTRAP_KEY] and reload the pool.
 *
 * This tool cannot create the owner. Only the setup form can, and only while
 * the guard row is armed and the key matches, so a stolen shell cannot quietly
 * replace the bootstrap rules with a script.
 */

define('ROOT',getenv('APP_ROOT') ?: dirname(__DIR__));
require ROOT.'/src/app.php';

$command=$argv[1] ?? 'status';

function out(string $line): void { echo $line,"\n"; }

function status(): int {
    $owner=admin_owner_exists();
    $row=admin_bootstrap_row();
    $key=admin_bootstrap_key();
    $sessions=(int)q('SELECT COUNT(*) FROM admin_sessions WHERE expires_at>? AND absolute_expires_at>?',[time(),time()])->fetchColumn();
    $failures=(int)q('SELECT COUNT(*) FROM admin_login_throttle')->fetchColumn();
    out('owner_exists: '.($owner ? 'yes' : 'no'));
    out('bootstrap_state: '.$row['state']);
    out('bootstrap_key: '.($key===null ? 'missing or shorter than '.ADMIN_BOOTSTRAP_MIN_KEY_LENGTH.' characters' : 'configured ('.strlen($key).' characters)'));
    out('setup_available: '.(admin_bootstrap_available() ? 'yes' : 'no'));
    out('live_admin_sessions: '.$sessions);
    out('throttle_entries: '.$failures);
    return 0;
}

function generate_key(array $args): int {
    $target=null;
    foreach ($args as $i=>$arg) {
        if ($arg==='--write') $target=$args[$i+1] ?? null;
    }
    $key=bin2hex(random_bytes(32));
    if ($target===null) {
        fwrite(STDERR,"Refusing to print the key. Pass --write <file> so it goes to a file only.\n");
        return 2;
    }
    $dir=dirname($target);
    if (!is_dir($dir) || !is_writable($dir)) { fwrite(STDERR,"Directory is not writable: $dir\n"); return 2; }
    if (file_put_contents($target,$key."\n",LOCK_EX)===false) { fwrite(STDERR,"Could not write $target\n"); return 2; }
    @chmod($target,0600);
    out('key_written: '.$target);
    out('key_length: '.strlen($key));
    out('next: set env[ADMIN_BOOTSTRAP_KEY] in the PHP-FPM pool to the file contents, reload the pool, then open /admin/setup once.');
    return 0;
}

switch ($command) {
    case 'status':
        exit(status());
    case 'key':
        exit(generate_key(array_slice($argv,2)));
    default:
        fwrite(STDERR,"Usage: php tools/admin-bootstrap.php status | key --write <file>\n");
        exit(2);
}
