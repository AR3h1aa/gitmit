<?php
/**
 * webhook.php
 * -----------
 * External trigger endpoint for GitHub / GitLab push events (or any service
 * that can issue a GET/POST).
 *
 * Usage examples:
 *
 *   POST /webhook.php?key=<APP_WEBHOOK_KEY>&project=<uuid>
 *   GET  /webhook.php?key=<APP_WEBHOOK_KEY>&project=<uuid>
 *
 * If APP_WEBHOOK_KEY is non-empty, the ?key= must match it.  The project
 * is then pulled and (if files changed) auto-deployed.
 */
require_once __DIR__ . '/inc/scanner.php';
require_once __DIR__ . '/inc/git.php';
require_once __DIR__ . '/inc/deployer.php';

header('Cache-Control: no-store');

$key = (string)($_GET['key'] ?? '');
if (APP_WEBHOOK_KEY !== '' && !hash_equals(APP_WEBHOOK_KEY, $key)) {
    json_error('Invalid webhook key.', 401);
}

$uuid = (string)($_GET['project'] ?? '');
if (!preg_match('/^[0-9a-fA-F-]{36}$/', $uuid)) {
    // Try to read from the GitHub-style JSON body
    $body = json_input();
    $uuid = (string)($body['project'] ?? '');
    if (!preg_match('/^[0-9a-fA-F-]{36}$/', $uuid)) {
        json_error('Missing project uuid.', 400);
    }
}

$p = project_by_uuid($uuid);
if (!$p) json_error('Project not found.', 404);

if (empty($p['git_remote'])) {
    json_error('Project has no git remote.', 400);
}

// perform a pull via the same code path as api.php?action=pull
require_once __DIR__ . '/api.php';
// api.php won't run its switch because ?action is empty, but we need the
// do_pull() function which it declared.  Call it directly:

$actor = 'webhook';
$git   = new Git();
$root  = norm_path($p['watch_folder']);

if (!$git->is_repo($root)) {
    json_error('Watch folder is not a git repository.', 400);
}

$r = $git->fetch_and_pull($root, (string)$p['git_branch']);
if (!empty($r['after'])) {
    db()->prepare('UPDATE projects SET last_remote_hash=? WHERE id=?')
        ->execute([$r['after'], $p['id']]);
}

log_activity($p['id'], 'pull', $r['updated'] ? 'Webhook pull: new commits' : 'Webhook pull: up to date', $actor);

if ($r['updated']) {
    (new Scanner())->scan($p);
    $dep = (new Deployer())->deploy($p);
    log_activity($p['id'], 'deploy', 'Webhook auto-deploy', $actor);
    $r['deploy'] = $dep;
}

json_ok(array_merge($r, ['source' => 'webhook']));
