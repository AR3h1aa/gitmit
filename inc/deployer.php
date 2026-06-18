<?php
/**
 * inc/deployer.php
 * ----------------
 * Mirrors the project storage folder into the deploy target folder using
 * plain PHP, while respecting the per-project deploy_ignore list.
 *
 * Before every deploy (and every rollback) a zip snapshot of the CURRENT
 * deploy_folder is stored under data/ so we can roll back to it later.
 *
 * The mirror is a full sync:  files present in source but not in target are
 * copied, files that changed are overwritten, files that disappeared from
 * source are removed from target.  Files matching deploy_ignore are skipped
 * on BOTH the copy side and the delete side (so ignored files manually added
 * to the deploy folder are left alone).
 */
require_once __DIR__ . '/functions.php';

class Deployer
{
    /** Deploy (mirror) project storage -> deploy_folder. */
    public function deploy(array $project, bool $takeBackup = true): array
    {
        $src = project_storage_dir($project);
        $dst = norm_path($project['deploy_folder']);

        if (!is_dir($src)) {
            return ['ok' => false, 'error' => 'Project storage folder missing'];
        }
        if (!is_dir($dst) && !@mkdir($dst, 0775, true)) {
            return ['ok' => false, 'error' => 'Cannot create deploy folder'];
        }

        $backup = null;
        if ($takeBackup && $this->folder_has_files($dst)) {
            $backup = $this->snapshot($project, $dst, 'pre-deploy');
        }

        $report = $this->mirror($project, $src, $dst);

        if ($report['ok']) {
            log_activity($project['id'], 'deploy',
                sprintf('%d copied, %d updated, %d removed%s',
                    $report['copied'], $report['updated'], $report['removed'],
                    $backup ? ', backup saved' : ''));
        }

        return array_merge($report, ['backup' => $backup]);
    }

    /**
     * Preview what *would* be deployed (no writes), respecting deploy_ignore.
     */
    public function preview(array $project): array
    {
        $src = project_storage_dir($project);
        $dst = norm_path($project['deploy_folder']);
        if (!is_dir($src)) return ['ok' => false, 'error' => 'Storage folder missing'];

        $live = $this->collect($src, $project);
        $have = is_dir($dst) ? $this->collect($dst, $project) : [];

        $copy = []; $update = []; $remove = [];
        foreach ($live as $path => $info) {
            if (!isset($have[$path])) $copy[] = $path;
            elseif ($have[$path]['hash'] !== $info['hash']) $update[] = $path;
        }
        foreach ($have as $path => $_) {
            if (!isset($live[$path])) $remove[] = $path;
        }
        return [
            'ok'     => true,
            'copy'   => $copy,
            'update' => $update,
            'remove' => $remove,
            'totals' => count($copy) + count($update) + count($remove),
        ];
    }

    // -----------------------------------------------------------------------
    //  Backups & rollback
    // -----------------------------------------------------------------------

    /** Snapshot a folder as a versioned zip and record it. */
    public function snapshot(array $project, string $folder, string $label): ?array
    {
        if (!class_exists('ZipArchive')) return null;
        $sub = join_path(APP_DATA_DIR, 'p' . $project['id']);
        if (!is_dir($sub)) @mkdir($sub, 0775, true);

        $stamp = gmdate('Ymd-His');
        $file  = join_path($sub, "v{$stamp}-" . short_id(6) . '.zip');

        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) return null;

        $count = 0; $size = 0;
        foreach ($this->collect($folder, $project) as $path => $info) {
            $abs = join_path($folder, $path);
            $zip->addFile($abs, $path);
            $count++;
            $size += $info['size'];
        }
        $zip->close();

        if ($count === 0) {
            @unlink($file);
            return null;
        }

        $stmt = db()->prepare(
            'INSERT INTO versions (project_id, label, archive, file_count, size_bytes)
             VALUES (?,?,?,?,?)'
        );
        $stmt->execute([$project['id'], $label . ' @ ' . gmdate('Y-m-d H:i:s'), $file, $count, $size]);
        $vid = (int)db()->lastInsertId();

        return ['version_id' => $vid, 'archive' => $file, 'files' => $count, 'size' => $size];
    }

    /** Roll back: extract a stored version archive over the deploy folder. */
    public function rollback(array $project, int $versionId): array
    {
        $stmt = db()->prepare('SELECT * FROM versions WHERE id = ? AND project_id = ?');
        $stmt->execute([$versionId, $project['id']]);
        $v = $stmt->fetch();
        if (!$v) return ['ok' => false, 'error' => 'version not found'];
        if (!is_file($v['archive'])) return ['ok' => false, 'error' => 'archive file missing'];

        $dst = norm_path($project['deploy_folder']);
        if (!is_dir($dst)) @mkdir($dst, 0775, true);

        // Safety snapshot of the current live deploy folder first.
        $this->snapshot($project, $dst, 'pre-rollback');

        // Wipe target (respecting deploy_ignore so ignored files survive) then extract.
        $this->wipe($dst, $project);

        $zip = new ZipArchive();
        if ($zip->open($v['archive']) !== true) {
            return ['ok' => false, 'error' => 'cannot open archive'];
        }
        $zip->extractTo($dst);
        $extracted = $zip->numFiles;
        $zip->close();

        log_activity($project['id'], 'rollback', 'restored version #' . $versionId);

        return ['ok' => true, 'restored_files' => $extracted, 'version_id' => $versionId];
    }

    // -----------------------------------------------------------------------
    //  Internals
    // -----------------------------------------------------------------------

    /**
     * Recursive mirror: copy changed files, delete gone files.
     * deploy_ignore is honoured on both the copy side and the delete side.
     */
    private function mirror(array $project, string $src, string $dst): array
    {
        $copied = 0; $updated = 0; $removed = 0;
        $live = $this->collect($src, $project);
        $have = is_dir($dst) ? $this->collect($dst, $project) : [];

        // Copy / update files
        foreach ($live as $path => $info) {
            $from = join_path($src, $path);
            $to   = join_path($dst, $path);
            if (!is_dir(dirname($to)) && !@mkdir(dirname($to), 0775, true)) {
                return ['ok' => false, 'error' => 'mkdir failed: ' . dirname($to)];
            }
            if (!isset($have[$path])) {
                $copied++;
            } elseif ($have[$path]['hash'] !== $info['hash']) {
                $updated++;
            } else {
                continue; // identical, skip the I/O
            }
            if (!@copy($from, $to)) {
                return ['ok' => false, 'error' => 'copy failed: ' . $to];
            }
        }

        // Remove files no longer in source (ignored files are never removed)
        foreach ($have as $path => $_) {
            if (!isset($live[$path])) {
                $target = join_path($dst, $path);
                if (is_file($target)) {
                    @unlink($target);
                    $removed++;
                }
            }
        }

        $this->prune_empty_dirs($dst);
        return ['ok' => true, 'copied' => $copied, 'updated' => $updated, 'removed' => $removed];
    }

    /**
     * Collect files in a folder as path => {hash,size}.
     * Skips deploy_ignore patterns (so previews, mirrors and backups all
     * agree on what is "part of the project").
     */
    private function collect(string $folder, array $project): array
    {
        $out = [];
        if (!is_dir($folder)) return $out;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $f) {
            if (!$f->isFile()) continue;
            $rel = rel_path($folder, $f->getPathname());
            if ($rel === '' || $rel === '.') continue;
            if (path_is_ignored($rel)) continue;
            if (is_deploy_ignored($project, $rel)) continue;
            $out[$rel] = [
                'hash' => hash_file('sha256', $f->getPathname()) ?: null,
                'size' => (int)$f->getSize(),
            ];
        }
        return $out;
    }

    private function folder_has_files(string $folder): bool
    {
        if (!is_dir($folder)) return false;
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)
        ) as $f) {
            if ($f->isFile()) return true;
        }
        return false;
    }

    /** Remove every file in a folder EXCEPT those matching deploy_ignore. */
    private function wipe(string $folder, array $project): void
    {
        if (!is_dir($folder)) return;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $rel = rel_path($folder, $f->getPathname());
            if (is_deploy_ignored($project, $rel)) continue;   // leave ignored files in place
            if ($f->isDir()) @rmdir($f->getPathname());
            else @unlink($f->getPathname());
        }
    }

    private function prune_empty_dirs(string $folder): void
    {
        if (!is_dir($folder)) return;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            if (!$f->isDir()) continue;
            $p = $f->getPathname();
            if ($p === $folder) continue;
            if ($this->is_empty_dir($p)) @rmdir($p);
        }
    }

    private function is_empty_dir(string $dir): bool
    {
        if (!is_dir($dir)) return false;
        return count(array_diff((array)scandir($dir), ['.', '..'])) === 0;
    }
}
