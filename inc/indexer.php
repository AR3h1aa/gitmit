<?php
/**
 * inc/indexer.php
 * ---------------
 * Builds a flat  path => [hash, size]  map of a folder tree, skipping the
 * entries listed in SCAN_IGNORE.  Used both for the accepted project storage
 * and for the temporary "drop" folders created during an upload.
 */
require_once __DIR__ . '/functions.php';

class Indexer
{
    /**
     * @return array<string,array{path:string,hash:?string,size:int}>
     */
    public function index(string $root): array
    {
        $root = norm_path($root);
        $out  = [];
        if (!is_dir($root)) return $out;

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $f) {
            if (!$f->isFile()) continue;
            $rel = rel_path($root, $f->getPathname());
            if ($rel === '' || $rel === '.') continue;
            if (path_is_ignored($rel)) continue;
            $out[$rel] = [
                'path' => $rel,
                'hash' => hash_file('sha256', $f->getPathname()) ?: null,
                'size' => (int)$f->getSize(),
            ];
        }
        return $out;
    }
}
