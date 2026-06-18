<?php
/**
 * inc/functions.php
 * -----------------
 * Shared helpers used across pages and API endpoints.
 */
require_once __DIR__ . '/../db.php';

// ----------------------------------------------------------------------------
//  HTTP / JSON helpers
// ----------------------------------------------------------------------------
function json_out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

function json_error(string $msg, int $code = 400, array $extra = []): void
{
    json_out(array_merge(['ok' => false, 'error' => $msg], $extra), $code);
}

function json_ok(array $payload = []): void
{
    json_out(array_merge(['ok' => true], $payload));
}

// XSS-safe escape for inline HTML
function e($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// ---------------------------------------------------------------------------
//  Project lookup
// ---------------------------------------------------------------------------
function project_by_uuid(string $uuid): ?array
{
    $stmt = db()->prepare('SELECT * FROM projects WHERE uuid = ? LIMIT 1');
    $stmt->execute([$uuid]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function project_by_id(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM projects WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function require_project_from_request(): array
{
    // Accept project UUID from query, POST or JSON body.
    $uuid = '';
    if (isset($_GET['project'])) {
        $uuid = (string)$_GET['project'];
    } elseif (isset($_POST['project'])) {
        $uuid = (string)$_POST['project'];
    } else {
        $raw = file_get_contents('php://input');
        if ($raw) {
            $j = json_decode($raw, true);
            if (is_array($j) && !empty($j['project'])) {
                $uuid = (string)$j['project'];
            }
        }
    }
    if (!preg_match('/^[0-9a-fA-F-]{36}$/', $uuid)) {
        json_error('Missing or invalid project id.', 404);
    }
    $proj = project_by_uuid($uuid);
    if (!$proj) {
        json_error('Project not found.', 404);
    }
    return $proj;
}

// ---------------------------------------------------------------------------
//  Path utilities (forward-slash normalised, works on Windows)
// ---------------------------------------------------------------------------
function norm_path(string $p): string
{
    $p = str_replace('\\', '/', $p);
    $p = preg_replace('#/{2,}#', '/', $p);
    return rtrim($p, '/');
}

function join_path(string ...$parts): string
{
    $parts = array_map(fn($p) => str_replace('\\', '/', $p), $parts);
    return norm_path(implode('/', $parts));
}

function is_inside(string $child, string $parent): bool
{
    $child  = norm_path($child);
    $parent = norm_path($parent);
    if ($child === $parent) return true;
    return str_starts_with($child, $parent . '/');
}

/**
 * Resolve a relative path safely inside a base directory.
 * Returns null on traversal attempt.
 */
function safe_resolve(string $base, string $relative): ?string
{
    $base = norm_path($base);
    $relative = ltrim(str_replace('\\', '/', $relative), '/');

    $parts = [];
    foreach (explode('/', $relative) as $seg) {
        if ($seg === '' || $seg === '.') continue;
        if ($seg === '..') { array_pop($parts); continue; }
        $parts[] = $seg;
    }
    $clean = implode('/', $parts);
    if ($clean === '') return $base;
    return join_path($base, $clean);
}

function rel_path(string $base, string $absolute): string
{
    $base = norm_path($base);
    $absolute = norm_path($absolute);
    if (!is_inside($absolute, $base)) return basename($absolute);
    $rel = substr($absolute, strlen($base) + 1);
    return $rel === false ? '' : $rel;
}

/** True if a relative path matches any SCAN_IGNORE fragment. */
function path_is_ignored(string $rel): bool
{
    foreach (SCAN_IGNORE as $bad) {
        if ($rel === $bad) return true;
        if (str_starts_with($rel, $bad . '/')) return true;
        if (str_contains($rel, '/' . $bad . '/')) return true;
    }
    return false;
}

// ---------------------------------------------------------------------------
//  Slugify  +  storage / staging paths
// ---------------------------------------------------------------------------
function slugify(string $name): string
{
    $name = trim($name);
    $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $name) ?? 'project';
    $name = preg_replace('/-+/', '-', $name) ?? 'project';
    $name = trim($name, '-.');
    if ($name === '') $name = 'project';
    return substr($name, 0, 60);
}

function project_storage_dir(array $project): string
{
    return norm_path($project['storage_path']);
}

function drop_temp_dir(string $dropId): string
{
    return join_path(APP_DATA_DIR, 'drops', $dropId);
}

// ---------------------------------------------------------------------------
//  Deploy-ignore glob matcher
//  Supports:  * (within a segment)   ** (across segments)   ? (single char)
// ---------------------------------------------------------------------------
function glob_to_regex(string $glob): string
{
    $glob = trim($glob);
    // collapse a/**/b style: treat '**/' as match-any-dir
    $len = strlen($glob);
    $regex = '';
    for ($i = 0; $i < $len; $i++) {
        $c = $glob[$i];
        if ($c === '*') {
            if (substr($glob, $i, 2) === '**') {
                $regex .= '.*';
                $i++; // skip second *
                // swallow an optional following slash so a/** matches a/x/y
                if ($glob[$i + 1] ?? '' === '/') $i++;
            } else {
                $regex .= '[^/]*';
            }
        } elseif ($c === '?') {
            $regex .= '[^/]';
        } elseif (preg_match('/[.\+()|^$\\\\{}\[\]]/', $c)) {
            $regex .= '\\' . $c;
        } else {
            $regex .= $c;
        }
    }
    return '#^' . $regex . '$#i';
}

/**
 * Is a relative file path ignored by the deploy-ignore list?
 * Combines the app-level DEPLOY_IGNORE and the project's own deploy_ignore.
 */
function is_deploy_ignored(array $project, string $rel): bool
{
    $patterns = DEPLOY_IGNORE;
    if (!empty($project['deploy_ignore'])) {
        foreach (preg_split('/\r?\n/', (string)$project['deploy_ignore']) as $line) {
            $line = trim($line);
            if ($line !== '' && $line[0] !== '#') $patterns[] = $line;
        }
    }
    foreach ($patterns as $pat) {
        if (preg_match(glob_to_regex($pat), $rel)) return true;
    }
    return false;
}

/** Parse + validate a newline-separated ignore list into a clean array. */
function parse_ignore_input(string $raw): array
{
    $out = [];
    foreach (preg_split('/\r?\n/', $raw) as $line) {
        $line = trim($line);
        if ($line !== '' && $line[0] !== '#') $out[] = $line;
    }
    return $out;
}

// ---------------------------------------------------------------------------
//  Misc helpers
// ---------------------------------------------------------------------------
function uuid(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function short_id(int $len = 6): string
{
    return substr(bin2hex(random_bytes(max(1, $len))), 0, $len);
}

function client_ip(): string
{
    foreach (['HTTP_X_FORWARDED_FOR','HTTP_X_REAL_IP','REMOTE_ADDR'] as $k) {
        if (!empty($_SERVER[$k])) {
            $ip = trim(explode(',', (string)$_SERVER[$k])[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
        }
    }
    return 'unknown';
}

function human_size(int $bytes): string
{
    if ($bytes < 1024) return $bytes . ' B';
    if ($bytes < 1048576) return round($bytes / 1024, 1) . ' KB';
    if ($bytes < 1073741824) return round($bytes / 1048576, 1) . ' MB';
    return round($bytes / 1073741824, 2) . ' GB';
}

function time_ago(string $dt): string
{
    $t = strtotime($dt . ' UTC') ?: strtotime($dt);
    $d = max(1, time() - $t);
    if ($d < 60)   return $d . 's ago';
    if ($d < 3600) return intdiv($d, 60) . 'm ago';
    if ($d < 86400) return intdiv($d, 3600) . 'h ago';
    return intdiv($d, 86400) . 'd ago';
}

function json_input(): array
{
    $raw = file_get_contents('php://input');
    if (!$raw) return [];
    $j = json_decode($raw, true);
    return is_array($j) ? $j : [];
}

// Recursively delete a directory tree.
function rrmdir(string $dir): void
{
    if (!is_dir($dir)) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

// ---------------------------------------------------------------------------
//  Activity log
// ---------------------------------------------------------------------------
function log_activity(int $projectId, string $action, ?string $detail = null, ?string $actor = null): void
{
    if ($actor === null) $actor = client_ip();
    $stmt = db()->prepare(
        'INSERT INTO activities (project_id, action, detail, actor) VALUES (?,?,?,?)'
    );
    $stmt->execute([$projectId, $action, $detail, $actor]);
}
