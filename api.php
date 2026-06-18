<?php
/**
 * api.php
 * -------
 * Single JSON API endpoint.  Every action is dispatched via ?action=<name>.
 *
 *   project_create, project_delete, project_update   (lifecycle)
 *   state                                            (dashboard summary)
 *
 *   stage_upload   -> receive dropped files, write to temp drop dir, build diff
 *   stage_view     -> show the pending diff for a drop
 *   stage_apply    -> confirm: copy into storage, deploy
 *   stage_discard  -> throw away a pending drop
 *
 *   preview, deploy, rollback
 *   files, file_get, file_save, file_create, file_delete
 *   versions, activity
 *   download (project | deploy | version)
 */
require_once __DIR__ . '/inc/staging.php';
require_once __DIR__ . '/inc/deployer.php';

$action = $_GET['action'] ?? '';

header('Cache-Control: no-store');

try {
    switch ($action) {

        // ---- Project lifecycle ------------------------------------------------
        case 'project_create':  project_create();  break;
        case 'project_delete':  project_delete();  break;
        case 'project_update':  project_update();  break;

        // ---- Dashboard summary ------------------------------------------------
        case 'state':           project_state();   break;

        // ---- Drag & drop -> staging -> diff -> apply --------------------------
        case 'stage_upload':    stage_upload();    break;
        case 'stage_view':      stage_view();      break;
        case 'stage_apply':     stage_apply();     break;
        case 'stage_discard':   stage_discard();   break;

        // ---- Deploy / rollback ------------------------------------------------
        case 'preview':         do_preview();      break;
        case 'deploy':          do_deploy();       break;
        case 'rollback':        do_rollback();     break;

        // ---- File browsing / editing ------------------------------------------
        case 'files':           list_files();      break;
        case 'file_get':        file_get();        break;
        case 'file_save':       file_save();       break;
        case 'file_create':     file_create();     break;
        case 'file_delete':     file_delete();     break;

        case 'versions':        list_versions();   break;
        case 'activity':        list_activity();   break;
        case 'download':        download();        break;

        default:
            json_error('Unknown or missing action.', 400);
    }
} catch (Throwable $ex) {
    json_error('Server error: ' . $ex->getMessage(), 500);
}

// ============================================================================
//  Project lifecycle
// ============================================================================
function project_create(): void
{
    $b = json_input();
    if (!$b) $b = $_POST;

    $name = trim((string)($b['name'] ?? ''));
    $desc = trim((string)($b['description'] ?? ''));
    if ($name === '') json_error('A project name is required.');

    $uuid  = uuid();
    $slug  = slugify($name);
    // unique storage folder per project:  storage/p<short>-<slug>/
    $store = join_path(APP_STORAGE_DIR, 'p' . short_id(8) . '-' . $slug);
    if (!@mkdir($store, 0775, true)) {
        json_error('Cannot create project storage dir: ' . $store, 500);
    }

    // deploy folder defaults under the configured deploy root
    $deploy = join_path(CFG_DEPLOY_ROOT, $slug);

    $stmt = db()->prepare(
        'INSERT INTO projects (uuid, name, description, deploy_folder, storage_path)
         VALUES (?,?,?,?,?)'
    );
    $stmt->execute([$uuid, $name, $desc ?: null, $deploy, $store]);
    $id = (int)db()->lastInsertId();

    log_activity($id, 'create', 'Project "' . $name . '" created');
    json_ok(['project' => $uuid, 'id' => $id, 'url' => 'project.php?p=' . $uuid]);
}

function project_delete(): void
{
    $p = require_project_from_request();

    // Remove storage dir
    $store = project_storage_dir($p);
    if (is_dir($store)) rrmdir($store);

    // Remove data dir backups + temp drops
    if (is_dir(join_path(APP_DATA_DIR, 'p' . $p['id']))) {
        rrmdir(join_path(APP_DATA_DIR, 'p' . $p['id']));
    }

    db()->prepare('DELETE FROM projects WHERE id = ?')->execute([$p['id']]);
    json_ok();
}

function project_update(): void
{
    $p = require_project_from_request();
    $b = json_input();
    if (!$b) $b = $_POST;

    $fields = [];
    $vals   = [];

    if (array_key_exists('name', $b)) {
        $v = trim((string)$b['name']);
        if ($v === '') json_error('name cannot be empty.');
        $fields[] = 'name = ?';
        $vals[]   = $v;
    }
    if (array_key_exists('description', $b)) {
        $fields[] = 'description = ?';
        $vals[]   = trim((string)$b['description']) ?: null;
    }
    if (array_key_exists('deploy_folder', $b)) {
        $fields[] = 'deploy_folder = ?';
        $vals[]   = norm_path((string)$b['deploy_folder']);
    }
    if (array_key_exists('deploy_ignore', $b)) {
        $fields[] = 'deploy_ignore = ?';
        $vals[]   = preg_replace('/\r\n?/', "\n", (string)$b['deploy_ignore']);
    }

    if (!$fields) json_error('Nothing to update.');
    $vals[] = $p['id'];
    db()->prepare('UPDATE projects SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($vals);
    log_activity($p['id'], 'edit', 'Updated settings');
    json_ok();
}

function project_state(): void
{
    $p   = require_project_from_request();
    $pdo = db();

    $st = $pdo->prepare(
        'SELECT status, COUNT(*) n FROM staging WHERE project_id=? GROUP BY status'
    );
    $st->execute([$p['id']]);
    $pending = ['new' => 0, 'changed' => 0, 'unchanged' => 0, 'delete' => 0];
    foreach ($st->fetchAll() as $r) $pending[$r['status']] = (int)$r['n'];

    $fc = $pdo->prepare('SELECT COUNT(*) n FROM files WHERE project_id=?');
    $fc->execute([$p['id']]);
    $fileCount = (int)$fc->fetchColumn();

    $vc = $pdo->prepare('SELECT COUNT(*) n FROM versions WHERE project_id=?');
    $vc->execute([$p['id']]);
    $versions = (int)$vc->fetchColumn();

    $lastAct = $pdo->prepare('SELECT MAX(created_at) m FROM activities WHERE project_id=?');
    $lastAct->execute([$p['id']]);
    $last = $lastAct->fetchColumn();

    json_ok([
        'project'       => $p,
        'files'         => $fileCount,
        'versions'      => $versions,
        'pending_drop'  => $pending,
        'last_activity' => $last,
    ]);
}

// ============================================================================
//  Drag & drop -> staging -> diff -> apply
// ============================================================================
function stage_upload(): void
{
    $p = require_project_from_request();

    if (empty($_FILES['files']) || empty($_FILES['files']['name'])) {
        json_error('No files received.');
    }

    // A drop can include optional "relative path" hints so that folder
    // structure is preserved.  The upload form supplies these as parallel
    // arrays:  files[] (binary) + paths[] (relative)  + base (dir prefix).
    $paths  = $_POST['paths'] ?? null;
    $base   = trim((string)($_POST['base'] ?? ''));
    $dropId = (string)($_POST['drop_id'] ?? uuid());
    if (!preg_match('/^[0-9a-fA-F-]{36}$/', $dropId)) $dropId = uuid();

    $dropDir = drop_temp_dir($dropId);
    if (is_dir($dropDir)) rrmdir($dropDir);
    @mkdir($dropDir, 0775, true);

    $files    = $_FILES['files'];
    $isMulti  = is_array($files['name']);
    $count    = $isMulti ? count($files['name']) : 1;
    $total    = 0;
    $saved    = [];

    for ($i = 0; $i < $count; $i++) {
        $name = $isMulti ? $files['name'][$i]     : $files['name'];
        $tmp  = $isMulti ? $files['tmp_name'][$i] : $files['tmp_name'];
        $size = $isMulti ? (int)$files['size'][$i] : (int)$files['size'];

        // Prefer the client-supplied relative path (preserves folders).
        if (is_array($paths) && isset($paths[$i]) && $paths[$i] !== '') {
            $rel = (string)$paths[$i];
        } else {
            $rel = basename((string)$name);
        }
        if ($base !== '') $rel = $base . '/' . $rel;

        $rel  = str_replace('\\', '/', $rel);
        $rel  = ltrim($rel, '/');
        $base_name = basename($rel);
        if ($base_name === '' || $base_name === '.') continue;
        if (str_contains($base_name, '..')) continue;

        if ($size > MAX_UPLOAD_BYTES) {
            $saved[] = ['name' => $rel, 'ok' => false, 'error' => 'file too large'];
            continue;
        }
        $total += $size;
        if ($total > MAX_DROP_TOTAL) {
            $saved[] = ['name' => $rel, 'ok' => false, 'error' => 'drop size limit reached'];
            break;
        }
        if (path_is_ignored($rel)) continue;

        $dest = safe_resolve($dropDir, $rel);
        if ($dest === null) continue;
        if (!is_dir(dirname($dest))) @mkdir(dirname($dest), 0775, true);

        if (move_uploaded_file($tmp, $dest)) {
            $saved[] = ['name' => $rel, 'ok' => true, 'size' => $size];
        } else {
            $saved[] = ['name' => $rel, 'ok' => false, 'error' => 'move failed'];
        }
    }

    $ok = array_filter($saved, fn($s) => !empty($s['ok']));
    if (!$ok) {
        if (is_dir($dropDir)) rrmdir($dropDir);
        json_error('No files were accepted in this drop.');
    }

    // Build the diff against the accepted snapshot.
    $stage = new Stage();
    $diff  = $stage->build($p, $dropId);

    log_activity($p['id'], 'upload',
        'Staged drop ' . substr($dropId, 0, 8) . ' (' . count($ok) . ' file(s))');

    json_ok([
        'drop_id' => $dropId,
        'saved'   => $saved,
        'counts'  => $diff['counts'],
        'diff'    => $diff,
    ]);
}

function stage_view(): void
{
    require_project_from_request();
    $dropId = (string)($_GET['drop_id'] ?? '');
    if (!preg_match('/^[0-9a-fA-F-]{36}$/', $dropId)) json_error('Invalid drop_id.');

    $stage = new Stage();
    $rows  = $stage->view($dropId);

    $grouped = ['new' => [], 'changed' => [], 'unchanged' => [], 'delete' => []];
    foreach ($rows as $r) $grouped[$r['status']][] = $r;

    json_ok([
        'drop_id' => $dropId,
        'items'   => $grouped,
        'counts'  => [
            'new'       => count($grouped['new']),
            'changed'   => count($grouped['changed']),
            'unchanged' => count($grouped['unchanged']),
            'delete'    => count($grouped['delete']),
            'total'     => count($grouped['new']) + count($grouped['changed']) + count($grouped['delete']),
        ],
    ]);
}

function stage_apply(): void
{
    $p = require_project_from_request();
    $b = json_input();
    if (!$b) $b = $_POST;

    $dropId = (string)($b['drop_id'] ?? '');
    if (!preg_match('/^[0-9a-fA-F-]{36}$/', $dropId)) json_error('Invalid drop_id.');

    $stage = new Stage();
    $r = $stage->apply($p, $dropId);
    if (empty($r['ok'])) json_error($r['error'] ?? 'apply failed', 500);

    // refresh accepted snapshot from disk (ground truth)
    $stage->resync_snapshot($p);

    // auto-deploy after apply
    $dep = (new Deployer())->deploy($p);
    if (empty($dep['ok'])) {
        json_error('Files applied but deploy failed: ' . ($dep['error'] ?? ''), 500, ['applied' => $r['applied']]);
    }

    json_ok(['applied' => $r['applied'], 'deploy' => $dep]);
}

function stage_discard(): void
{
    require_project_from_request();
    $b = json_input();
    if (!$b) $b = $_POST;
    $dropId = (string)($b['drop_id'] ?? '');
    if (!preg_match('/^[0-9a-fA-F-]{36}$/', $dropId)) json_error('Invalid drop_id.');

    (new Stage())->discard($dropId);
    json_ok();
}

// ============================================================================
//  Deploy / rollback
// ============================================================================
function do_preview(): void
{
    $p = require_project_from_request();
    json_ok((new Deployer())->preview($p));
}

function do_deploy(): void
{
    $p = require_project_from_request();
    $r = (new Deployer())->deploy($p);
    if (empty($r['ok'])) json_error($r['error'] ?? 'deploy failed', 500);
    json_ok($r);
}

function do_rollback(): void
{
    $p = require_project_from_request();
    $b = json_input();
    $vid = (int)($b['version_id'] ?? ($_GET['version_id'] ?? 0));
    if (!$vid) json_error('version_id required');
    $r = (new Deployer())->rollback($p, $vid);
    if (empty($r['ok'])) json_error($r['error'] ?? 'rollback failed', 500);
    json_ok($r);
}

// ============================================================================
//  Files
// ============================================================================
function list_files(): void
{
    $p = require_project_from_request();
    $stmt = db()->prepare(
        'SELECT path, size, updated_at FROM files
         WHERE project_id=? ORDER BY path ASC LIMIT 2000'
    );
    $stmt->execute([$p['id']]);
    json_ok(['items' => $stmt->fetchAll()]);
}

function file_get(): void
{
    $p = require_project_from_request();
    $rel = (string)($_GET['path'] ?? '');
    $abs = safe_resolve(project_storage_dir($p), $rel);
    if ($abs === null || !is_file($abs)) json_error('File not found', 404);
    if (@filesize($abs) > MAX_EDIT_BYTES) json_error('File too large for inline editor.');
    $content = @file_get_contents($abs);
    if ($content === false) json_error('Cannot read file', 500);
    json_ok(['path' => $rel, 'content' => $content, 'size' => filesize($abs)]);
}

function file_save(): void
{
    $p = require_project_from_request();
    $b = json_input();
    $rel = (string)($b['path'] ?? '');
    $content = (string)($b['content'] ?? '');
    if (strlen($content) > MAX_EDIT_BYTES) json_error('Content too large.');
    $store = project_storage_dir($p);
    $abs = safe_resolve($store, $rel);
    if ($abs === null) json_error('Invalid path.');
    if (!is_dir(dirname($abs))) @mkdir(dirname($abs), 0775, true);
    if (@file_put_contents($abs, $content) === false) json_error('Cannot write file', 500);

    (new Stage())->resync_snapshot($p);
    log_activity($p['id'], 'edit', 'Saved ' . $rel);
    json_ok(['path' => $rel]);
}

function file_create(): void
{
    $p = require_project_from_request();
    $b = json_input();
    $rel = ltrim(str_replace('\\', '/', trim((string)($b['path'] ?? ''))), '/');
    if ($rel === '') json_error('path required.');
    $content = (string)($b['content'] ?? '');
    $store = project_storage_dir($p);
    $abs = safe_resolve($store, $rel);
    if ($abs === null) json_error('Invalid path.');
    if (is_file($abs)) json_error('File already exists.');
    if (!is_dir(dirname($abs))) @mkdir(dirname($abs), 0775, true);
    @file_put_contents($abs, $content);

    (new Stage())->resync_snapshot($p);
    log_activity($p['id'], 'edit', 'Created file ' . $rel);
    json_ok(['path' => $rel]);
}

function file_delete(): void
{
    $p = require_project_from_request();
    $b = json_input();
    $rel = (string)($b['path'] ?? '');
    $store = project_storage_dir($p);
    $abs = safe_resolve($store, $rel);
    if ($abs === null || !is_file($abs)) json_error('File not found', 404);

    // trash it
    $trash = join_path(APP_DATA_DIR, 'trash', 'p' . $p['id'], $rel);
    if (!is_dir(dirname($trash))) @mkdir(dirname($trash), 0775, true);
    @rename($abs, $trash);
    @unlink($abs);

    (new Stage())->resync_snapshot($p);
    log_activity($p['id'], 'delete', 'Deleted ' . $rel);
    json_ok();
}

// ============================================================================
//  Versions / activity
// ============================================================================
function list_versions(): void
{
    $p = require_project_from_request();
    $stmt = db()->prepare(
        'SELECT id, label, file_count, size_bytes, created_at
         FROM versions WHERE project_id=? ORDER BY created_at DESC LIMIT 200'
    );
    $stmt->execute([$p['id']]);
    json_ok(['items' => $stmt->fetchAll()]);
}

function list_activity(): void
{
    $p = require_project_from_request();
    $stmt = db()->prepare(
        'SELECT action, detail, actor, created_at FROM activities
         WHERE project_id=? ORDER BY created_at DESC LIMIT 300'
    );
    $stmt->execute([$p['id']]);
    json_ok(['items' => $stmt->fetchAll()]);
}

// ============================================================================
//  Download
// ============================================================================
function download(): void
{
    $p = require_project_from_request();
    $which = $_GET['which'] ?? 'project';
    $vid   = (int)($_GET['version_id'] ?? 0);

    if ($vid > 0) {
        $stmt = db()->prepare('SELECT * FROM versions WHERE id=? AND project_id=?');
        $stmt->execute([$vid, $p['id']]);
        $v = $stmt->fetch();
        if (!$v || !is_file($v['archive'])) {
            http_response_code(404); echo 'Version archive not found.'; exit;
        }
        stream_file($v['archive'], basename($v['archive']));
        return;
    }

    if ($which === 'deploy') {
        $src  = norm_path($p['deploy_folder']);
        $name = slugify($p['name']) . '-deployed.zip';
    } else {
        $src  = project_storage_dir($p);
        $name = slugify($p['name']) . '-project.zip';
    }

    if (!is_dir($src)) {
        http_response_code(404); echo 'Folder not found.'; exit;
    }

    $tmp = join_path(APP_DATA_DIR, 'dl-' . short_id(8) . '.zip');
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        http_response_code(500); echo 'Cannot create zip.'; exit;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($it as $f) {
        $rel = rel_path($src, $f->getPathname());
        if ($rel === '' || $rel === '.') continue;
        if (path_is_ignored($rel)) continue;
        if (is_deploy_ignored($p, $rel)) continue;
        $zip->addFile($f->getPathname(), $rel);
    }
    $zip->close();

    stream_file($tmp, $name);
    @unlink($tmp);
}

function stream_file(string $abs, string $name): void
{
    header('Content-Type: application/zip');
    header('Content-Length: ' . filesize($abs));
    header('Content-Disposition: attachment; filename="' . str_replace('"', '', $name) . '"');
    while (ob_get_level() > 0) ob_end_flush();
    readfile($abs);
}
