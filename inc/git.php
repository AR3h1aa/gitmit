<?php
/**
 * inc/git.php
 * -----------
 * Thin wrapper around the `git` CLI.  Every shell call is built from a
 * hard-allow-list of sub-commands (no user-controlled sub-command) and the
 * only data passed to the process is the repository path / branch name,
 * which is escaped via escapeshellarg().
 */
require_once __DIR__ . '/functions.php';

class Git
{
    private string $bin;
    private string $cwd;

    public function __construct(string $bin = APP_GIT_BIN)
    {
        $this->bin = $bin;
    }

    public function is_repo(string $folder): bool
    {
        return is_dir(join_path($folder, '.git'));
    }

    public function init(string $folder): bool
    {
        if ($this->is_repo($folder)) return true;
        $r = $this->exec($folder, ['init']);
        return $r['code'] === 0;
    }

    public function current_branch(string $folder): ?string
    {
        $r = $this->exec($folder, ['rev-parse', '--abbrev-ref', 'HEAD']);
        if ($r['code'] !== 0) return null;
        $v = trim($r['out']);
        return $v === '' ? null : $v;
    }

    public function local_head(string $folder): ?string
    {
        $r = $this->exec($folder, ['rev-parse', 'HEAD']);
        if ($r['code'] !== 0) return null;
        $v = trim($r['out']);
        return $v === '' ? null : $v;
    }

    public function remote_head(string $folder, string $branch): ?string
    {
        // ls-remote does not modify the working tree, ideal for "is there new work?"
        $r = $this->exec($folder, ['ls-remote', 'origin', $branch]);
        if ($r['code'] !== 0) return null;
        foreach (preg_split('/\r?\n/', trim($r['out'])) as $line) {
            if ($line === '') continue;
            [$sha] = preg_split('/\s+/', $line, 2);
            return $sha;
        }
        return null;
    }

    public function fetch_and_pull(string $folder, string $branch): array
    {
        if (!$this->is_repo($folder)) {
            return ['ok' => false, 'error' => 'Not a git repository'];
        }

        // Make sure HEAD points at the branch we want
        $cur = $this->current_branch($folder);
        if ($cur !== null && $cur !== $branch) {
            $this->exec($folder, ['checkout', $branch]);
        }

        $fetch = $this->exec($folder, ['fetch', 'origin', $branch]);
        if ($fetch['code'] !== 0) {
            return ['ok' => false, 'error' => 'fetch failed: ' . $fetch['err']];
        }

        $before = $this->local_head($folder);
        $pull = $this->exec($folder, ['pull', '--ff-only', 'origin', $branch]);
        $after = $this->local_head($folder);

        return [
            'ok'         => $pull['code'] === 0,
            'before'     => $before,
            'after'      => $after,
            'updated'    => $before !== $after,
            'output'     => trim($pull['out'] . "\n" . $pull['err']),
            'error'      => $pull['code'] === 0 ? null : 'pull failed',
        ];
    }

    public function log(string $folder, int $limit = 5): array
    {
        $fmt = '%H%x1f%an%x1f%ad%x1f%s';   // sha \x1f author \x1f date \x1f subject
        $r = $this->exec($folder, ['log', '-' . max(1, $limit), '--pretty=format:' . $fmt]);
        if ($r['code'] !== 0) return [];
        $rows = [];
        foreach (preg_split('/\r?\n/', trim($r['out'])) as $line) {
            if ($line === '') continue;
            [$sha, $author, $date, $subject] = array_pad(explode("\x1f", $line), 4, '');
            $rows[] = compact('sha', 'author', 'date', 'subject');
        }
        return $rows;
    }

    /**
     * Run a git sub-command.  Only sub-commands from a fixed allow-list are
     * accepted; arguments are escaped with escapeshellarg().
     */
    private function exec(string $cwd, array $args): array
    {
        $allow = [
            'init','rev-parse','ls-remote','fetch','pull','checkout','log',
            'config','reset','status',
        ];
        $sub = $args[0] ?? '';
        if (!in_array($sub, $allow, true)) {
            return ['code' => 1, 'out' => '', 'err' => "disallowed git sub-command: $sub"];
        }

        $parts = [$this->bin, '-C', escapeshellarg($cwd)];
        foreach ($args as $i => $a) {
            if ($i === 0) {
                $parts[] = $a;                 // sub-command from allow-list
                continue;
            }
            $parts[] = escapeshellarg($a);
        }
        $cmd = implode(' ', $parts);

        $out = ''; $err = ''; $code = 0;
        exec($cmd . ' 2>&1', $outputLines, $code);   // 2>&1 so stderr is captured
        $out = implode("\n", $outputLines);

        return ['code' => (int)$code, 'out' => $out, 'err' => $err];
    }
}
