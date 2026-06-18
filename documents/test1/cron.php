<?php
/**
 * cron.php
 * --------
 * Cron-like auto-pull runner.  Invoke from the OS scheduler:
 *
 *   Windows (SchTasks), every 5 minutes:
 *     schtasks /Create /SC MINUTE /MO 5 /TN LocalGitPull
 *        /TR "C:\laragon\bin\php\php-8.x\php.exe C:\path\to\cron.php"
 *
 *   Linux (crontab):
 *     */5 * * * *  /usr/bin/php /var/www/local-github/cron.php
 *
 * For every project whose auto_pull_minutes > 0 and whose interval has
 * elapsed since the last activity of kind 'pull', this script:
 *   1. ls-remote to see if remote HEAD moved
 *   2. if yes -> git pull
 *   3. rescan watch folder
 *   4. auto-deploy to the target folder
 *
 * Run from CLI or HTTP (HTTP is fine for Laragon + a browser hit).
 */
require_once __DIR__ . '/inc/scanner.php';
require_once __DIR__ . '/inc/git.php';
require_once __DIR__ . '/inc/deployer.php';

$isCli = php_sapi_name() === 'cli';
function cron_log(string $msg): void
{
    global $isCli;
    if ($isCli) echo date('c') . '  ' . $msg . "\n";
}

cron_log('cron.php starting');

// Find every project with auto-pull enabled.
$rows = db()->query(
    "SELECT p.* FROM projects p
     WHERE p.auto_pull_minutes > 0
       AND p.git_remote IS NOT NULL
       AND p.git_remote <> ''"
)->fetchAll();

$git      = new Git();
$scanner  = new Scanner();
$deployer = new Deployer();
$now      = time();

foreach ($rows as $p) {
    $interval = (int)$p['auto_pull_minutes'] * 60;

    // When did we last successfully pull?
    $stmt = db()->prepare(
        "SELECT MAX(created_at) AS last FROM activities
         WHERE project_id=? AND action='pull'"
    );
    $stmt->execute([$p['id']]);
    $last = $stmt->fetchColumn();
    $lastTs = $last ? strtotime($last . ' UTC') : 0;

    if ($lastTs && ($now - $lastTs) < $interval) {
        cron_log("  [{$p['name']}] skipped (interval not elapsed)");
        continue;
    }

    cron_log("  [{$p['name']}] checking remote ...");
    $root   = norm_path($p['watch_folder']);
    $branch = (string)$p['git_branch'];

    if (!$git->is_repo($root)) {
        cron_log("    not a repo, skipping");
        continue;
    }

    $remoteHead = $git->remote_head($root, $branch);
    if (!$remoteHead) {
        cron_log("    could not read remote HEAD");
        continue;
    }

    $localHead = $git->local_head($root);

    if ($remoteHead === $localHead) {
        // nothing new; still record a lightweight ping so the interval check works
        db()->prepare('UPDATE projects SET last_remote_hash=? WHERE id=?')
            ->execute([$remoteHead, $p['id']]);
        log_activity($p['id'], 'pull', 'Auto-check: up to date', 'cron');
        cron_log("    up to date ($remoteHead)");
        continue;
    }

    cron_log("    remote moved $localHead -> $remoteHead, pulling");
    $r = $git->fetch_and_pull($root, $branch);
    if (!$r['ok']) {
        log_activity($p['id'], 'pull', 'Auto-pull failed: ' . ($r['error'] ?? ''), 'cron');
        cron_log("    pull failed: " . ($r['error'] ?? ''));
        continue;
    }

    db()->prepare('UPDATE projects SET last_remote_hash=? WHERE id=?')
        ->execute([$r['after'] ?? $remoteHead, $p['id']]);
    log_activity($p['id'], 'pull', 'Auto-pull: new commits', 'cron');

    $scanner->scan($p);
    $dep = $deployer->deploy($p);
    log_activity($p['id'], 'deploy', 'Auto-deploy after cron pull', 'cron');
    cron_log("    deployed: " . json_encode($dep));
}

cron_log('cron.php done');

if (!$isCli) {
    header('Content-Type: text/plain');
    echo "cron OK\n";
}
