<?php
/**
 * inc/scanner.php
 * ---------------
 * Walks a project's watch_folder, hashes every file, compares against the
 * stored snapshot in `files` and records every add / modify / delete into
 * `changes`.  Returns a structured diff.
 */
require_once __DIR__ . '/functions.php';

class Scanner
{
    private array $ignore;

    public function __construct()
    {
        $this->ignore = SCAN_IGNORE;
    }

    /**
     * Scan a project, persist the new snapshot and return a diff report.
     */
    public function scan(array $project): array
    {
        $root = norm_path($project['watch_folder']);
        $pdo  = db();

        if (!is_dir($root)) {
            return ['ok' => false, 'error' => 'Watch folder does not exist: ' . $root];
        }

        // Load the previous snapshot (path => hash)
        $prev = $pdo->prepare('SELECT path, hash, size, mtime FROM files WHERE project_id = ?');
        $prev->execute([$project['id']]);
        $old = [];
        foreach ($prev->fetchAll() as $r) {
            $old[$r['path']] = $r;
        }

        // Walk the live tree
        $live = $this->walk($root);

        // Diff
        $added    = [];
        $modified = [];
        $deleted  = [];
        $now      = date('Y-m-d H:i:s');

        $insert   = $pdo->prepare(
            'INSERT INTO files (project_id, path, is_dir, hash, size, mtime, state)
             VALUES (?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
                is_dir=VALUES(is_dir), hash=VALUES(hash), size=VALUES(size),
                mtime=VALUES(mtime), state=VALUES(state), updated_at=NOW()'
        );
        $logChange = $pdo->prepare(
            'INSERT INTO changes (project_id, path, kind, hash_before, hash_after)
             VALUES (?,?,?,?,?)'
        );

        // Process live entries
        foreach ($live as $path => $info) {
            $state = 'unchanged';
            $oldInfo = $old[$path] ?? null;
            if (!$oldInfo) {
                $state = 'added';
                $added[$path] = $info;
            } elseif ((string)$oldInfo['hash'] !== (string)$info['hash']) {
                $state = 'modified';
                $modified[$path] = $info;
            }
            $info['state'] = $state;
            $insert->execute([
                $project['id'], $path, $info['is_dir'] ? 1 : 0,
                $info['hash'], $info['size'], $info['mtime'], $state,
            ]);
            if ($state === 'added') {
                $logChange->execute([$project['id'], $path, 'added', null, $info['hash']]);
            } elseif ($state === 'modified') {
                $logChange->execute([$project['id'], $path, 'modified', $oldInfo['hash'], $info['hash']]);
            }
            unset($old[$path]);
        }

        // Anything left in $old was deleted
        foreach ($old as $path => $r) {
            $deleted[$path] = $r;
            $logChange->execute([$project['id'], $path, 'deleted', $r['hash'], null]);
            // mark snapshot row deleted
            $pdo->prepare('UPDATE files SET state=?, hash=NULL, size=0 WHERE project_id=? AND path=?')
                ->execute(['deleted', $project['id'], $path]);
        }

        // Mark everything remaining unchanged
        $pdo->prepare('UPDATE files SET state=? WHERE project_id=? AND state NOT IN (?,?)')
            ->execute(['unchanged', $project['id'], 'added', 'modified']);

        $total = count($added) + count($modified) + count($deleted);

        log_activity($project['id'], 'scan',
            $total . ' change(s): +' . count($added) . ' ~' . count($modified) . ' -' . count($deleted));

        return [
            'ok'        => true,
            'added'     => array_keys($added),
            'modified'  => array_keys($modified),
            'deleted'   => array_keys($deleted),
            'total'     => $total,
            'scanned'   => count($live),
        ];
    }

    /**
     * Recursive directory walk.
     * @return array<string,array{path:string,hash:?string,size:int,mtime:?string,is_dir:bool}>
     */
    private function walk(string $root, ?string $sub = null): array
    {
        $out  = [];
        $base = $sub === null ? $root : join_path($root, $sub);
        if (!is_dir($base)) return $out;

        foreach ((array)scandir($base) as $name) {
            if ($name === '.' || $name === '..') continue;
            if (in_array($name, $this->ignore, true)) continue;

            $abs = join_path($base, $name);
            $rel = $sub === null ? $name : $sub . '/' . $name;

            if (is_dir($abs)) {
                $out[$rel] = [
                    'path'   => $rel,
                    'hash'   => null,
                    'size'   => 0,
                    'mtime'  => null,
                    'is_dir' => true,
                ];
                foreach ($this->walk($root, $rel) as $p => $info) {
                    $out[$p] = $info;
                }
                continue;
            }

            if (!is_file($abs)) continue;
            $size = @filesize($abs) ?: 0;
            $hash = hash_file('sha256', $abs) ?: null;
            $mtime = @filemtime($abs);
            $out[$rel] = [
                'path'   => $rel,
                'hash'   => $hash,
                'size'   => (int)$size,
                'mtime'  => $mtime ? gmdate('Y-m-d H:i:s', $mtime) : null,
                'is_dir' => false,
            ];
        }
        return $out;
    }
}
