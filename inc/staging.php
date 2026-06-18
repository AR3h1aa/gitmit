<?php
/**
 * inc/staging.php
 * ---------------
 * The diff + confirm engine that replaces the old folder scanner.
 *
 *  Flow:
 *    1. Files dropped through the UI are written to a temp "drop" folder
 *       (data/drops/<drop_id>/) by api.php -> stage_upload().
 *    2. Stage::build() indexes the drop, indexes the accepted snapshot,
 *       computes a diff and stores it in the `staging` table grouped by
 *       drop_id.
 *    3. The UI shows the diff (added / modified / deleted).
 *    4. On confirmation -> Stage::apply() copies new/changed files into the
 *       project storage, removes deleted ones, updates the `files` snapshot,
 *       cleans the temp folder and triggers a deploy.
 *
 *  Deletion semantics (merge model):
 *    A drop is a MERGE of the files it contains.  A stored file is flagged
 *    "delete" only when it lives in a directory that the user actually
 *    dropped a file into (the directory is "touched").  Dropping a single
 *    file therefore never wipes unrelated folders; dropping a whole folder
 *    again makes missing files inside it show up as deletions.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/indexer.php';

class Stage
{
    private Indexer $indexer;

    public function __construct()
    {
        $this->indexer = new Indexer();
    }

    /**
     * Build the diff for a drop and persist it to the staging table.
     *
     * @return array  structured diff + drop_id
     */
    public function build(array $project, string $dropId): array
    {
        $dropDir   = drop_temp_dir($dropId);
        $storage   = project_storage_dir($project);

        if (!is_dir($dropDir)) {
            return ['ok' => false, 'error' => 'Drop folder not found'];
        }

        $dropped  = $this->indexer->index($dropDir);   // path => {hash,size}
        $accepted = $this->accepted_snapshot($project['id']);

        // Directories "touched" by this drop (parent dir of each dropped file).
        $touchedDirs = [];
        foreach ($dropped as $p => $_) {
            $dir = dirname($p);
            $touchedDirs[$dir] = true;
            // also mark ancestor dirs up to root as touched, so dropping into
            // src/sub picks up deletes tracked at src/ level too
            while ($dir !== '.' && $dir !== '') {
                $touchedDirs[$dir] = true;
                $nd = dirname($dir);
                if ($nd === $dir) break;
                $dir = $nd;
            }
        }

        $new       = [];
        $changed   = [];
        $unchanged = [];
        $delete    = [];

        foreach ($dropped as $p => $info) {
            if (!isset($accepted[$p])) {
                $new[$p] = $info;
            } elseif ($accepted[$p]['hash'] !== $info['hash']) {
                $changed[$p] = ['after' => $info, 'before' => $accepted[$p]];
            } else {
                $unchanged[$p] = $info;
            }
        }

        // Deletions: accepted file missing from drop, inside a touched dir.
        foreach ($accepted as $p => $info) {
            if (isset($dropped[$p])) continue;
            $dir = dirname($p);
            if (isset($touchedDirs[$dir])) {
                $delete[$p] = $info;
            }
        }

        // Persist to staging table (replace any previous content for this drop)
        $pdo = db();
        $pdo->prepare('DELETE FROM staging WHERE drop_id = ?')->execute([$dropId]);

        $ins = $pdo->prepare(
            'INSERT INTO staging (project_id, drop_id, path, status, hash_after, hash_before, size)
             VALUES (?,?,?,?,?,?,?)'
        );
        foreach ($new as $p => $i) {
            $ins->execute([$project['id'], $dropId, $p, 'new',       $i['hash'], null,            $i['size']]);
        }
        foreach ($changed as $p => $c) {
            $ins->execute([$project['id'], $dropId, $p, 'changed',   $c['after']['hash'], $c['before']['hash'], $c['after']['size']]);
        }
        foreach ($unchanged as $p => $i) {
            $ins->execute([$project['id'], $dropId, $p, 'unchanged', $i['hash'], $i['hash'], $i['size']]);
        }
        foreach ($delete as $p => $i) {
            $ins->execute([$project['id'], $dropId, $p, 'delete',    null, $i['hash'], 0]);
        }

        return [
            'ok'        => true,
            'drop_id'   => $dropId,
            'summary'   => [
                'new'       => array_keys($new),
                'changed'   => array_keys($changed),
                'unchanged' => array_keys($unchanged),
                'delete'    => array_keys($delete),
            ],
            'counts' => [
                'new'       => count($new),
                'changed'   => count($changed),
                'unchanged' => count($unchanged),
                'delete'    => count($delete),
                'total'     => count($new) + count($changed) + count($delete),
            ],
            'files' => [
                'new'     => $this->withSize($new),
                'changed' => $this->withSizeChanged($changed),
                'delete'  => $this->withSize($delete),
            ],
        ];
    }

    /**
     * Apply a confirmed staging set: write files into storage, delete removed
     * ones, refresh the `files` snapshot, clean the drop temp folder.
     */
    public function apply(array $project, string $dropId): array
    {
        $pdo     = db();
        $dropDir = drop_temp_dir($dropId);
        $storage = project_storage_dir($project);

        if (!is_dir($storage) && !@mkdir($storage, 0775, true)) {
            return ['ok' => false, 'error' => 'Cannot create storage dir'];
        }

        $stmt = $pdo->prepare(
            'SELECT path, status, size FROM staging WHERE drop_id = ? AND project_id = ?'
        );
        $stmt->execute([$dropId, $project['id']]);
        $rows = $stmt->fetchAll();

        if (!$rows) {
            return ['ok' => false, 'error' => 'No staging set for this drop id'];
        }

        $appliedNew  = 0; $appliedMod = 0; $appliedDel = 0;
        $upsert = $pdo->prepare(
            'INSERT INTO files (project_id, path, hash, size)
             VALUES (?,?,?,?)
             ON DUPLICATE KEY UPDATE hash=VALUES(hash), size=VALUES(size), updated_at=NOW()'
        );
        $rmFile = $pdo->prepare('DELETE FROM files WHERE project_id=? AND path=?');

        foreach ($rows as $r) {
            $rel    = (string)$r['path'];
            $status = $r['status'];

            if ($status === 'new' || $status === 'changed') {
                $from = safe_resolve($dropDir, $rel);
                $to   = safe_resolve($storage, $rel);
                if (!$from || !is_file($from)) continue;
                if (!is_dir(dirname($to))) @mkdir(dirname($to), 0775, true);
                if (!@copy($from, $to)) {
                    return ['ok' => false, 'error' => 'copy failed: ' . $rel];
                }
                $hash = hash_file('sha256', $to);
                $size = (int)@filesize($to);
                $upsert->execute([$project['id'], $rel, $hash, $size]);
                $status === 'new' ? $appliedNew++ : $appliedMod++;

            } elseif ($status === 'delete') {
                $abs = safe_resolve($storage, $rel);
                if ($abs && is_file($abs)) @unlink($abs);
                $rmFile->execute([$project['id'], $rel]);
                $appliedDel++;
            }
            // unchanged -> nothing to do
        }

        // Tidy up empty directories left after deletions
        $this->prune_empty_dirs($storage);

        // Clean the temp drop folder
        if (is_dir($dropDir)) rrmdir($dropDir);

        // Remove the staging rows now that they are applied
        $pdo->prepare('DELETE FROM staging WHERE drop_id = ?')->execute([$dropId]);

        log_activity($project['id'], 'apply',
            sprintf('Confirmed drop: +%d ~%d -%d', $appliedNew, $appliedMod, $appliedDel));

        return [
            'ok'      => true,
            'applied' => ['new' => $appliedNew, 'modified' => $appliedMod, 'deleted' => $appliedDel],
        ];
    }

    /** Discard a pending drop without touching storage. */
    public function discard(string $dropId): array
    {
        $dropDir = drop_temp_dir($dropId);
        if (is_dir($dropDir)) rrmdir($dropDir);
        db()->prepare('DELETE FROM staging WHERE drop_id = ?')->execute([$dropId]);
        return ['ok' => true];
    }

    /**
     * Return the staging set for a drop without re-computing.
     */
    public function view(string $dropId): array
    {
        $stmt = db()->prepare(
            'SELECT path, status, hash_before, hash_after, size FROM staging
             WHERE drop_id = ? ORDER BY status, path'
        );
        $stmt->execute([$dropId]);
        return $stmt->fetchAll();
    }

    /**
     * Re-index the storage folder and refresh the `files` snapshot from disk.
     * Called after applies / deletes so the snapshot is the ground truth.
     */
    public function resync_snapshot(array $project): void
    {
        $storage = project_storage_dir($project);
        $live    = $this->indexer->index($storage);
        $pdo     = db();
        $pdo->prepare('DELETE FROM files WHERE project_id = ?')->execute([$project['id']]);

        $ins = $pdo->prepare(
            'INSERT INTO files (project_id, path, hash, size) VALUES (?,?,?,?)'
        );
        foreach ($live as $p => $i) {
            $ins->execute([$project['id'], $p, $i['hash'], $i['size']]);
        }
    }

    // -----------------------------------------------------------------------
    //  Internals
    // -----------------------------------------------------------------------

    /** Load the accepted snapshot from the `files` table. */
    private function accepted_snapshot(int $projectId): array
    {
        $stmt = db()->prepare('SELECT path, hash, size FROM files WHERE project_id = ?');
        $stmt->execute([$projectId]);
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $out[$r['path']] = ['path' => $r['path'], 'hash' => $r['hash'], 'size' => (int)$r['size']];
        }
        return $out;
    }

    private function withSize(array $map): array
    {
        $out = [];
        foreach ($map as $p => $i) $out[] = ['path' => $p, 'size' => $i['size'] ?? 0];
        return $out;
    }

    private function withSizeChanged(array $map): array
    {
        $out = [];
        foreach ($map as $p => $c) $out[] = ['path' => $p, 'size' => $c['after']['size'] ?? 0];
        return $out;
    }

    private function prune_empty_dirs(string $root): void
    {
        if (!is_dir($root)) return;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            if (!$f->isDir()) continue;
            $p = $f->getPathname();
            if ($p === $root) continue;
            $entries = array_diff((array)scandir($p), ['.', '..']);
            if (empty($entries)) @rmdir($p);
        }
    }
}
