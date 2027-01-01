<?php

namespace XeDeveloper;

/**
 * Git for one app's folder: what changed, branches, recent commits, diffs; committing and branching here (quick, on
 * this computer); pull, push and fetch as jobs (they talk to GitHub). Always `git` with an argument list.
 */
final class Git
{
    /** For jobs and quick calls: never stop to ask for a password (sign in with gh instead), never open an editor. */
    public const ENV = ['GIT_TERMINAL_PROMPT' => '0', 'GIT_EDITOR' => 'true', 'GIT_PAGER' => 'cat', 'LC_ALL' => 'C'];

    public static function Available(): bool
    {
        return Proc::Which('git') !== null;
    }

    /** @return array{code: int, out: string, timedOut: bool} */
    public static function Run(string $root, array $args, int $timeout = 30): array
    {
        return Proc::Run(['git', '-c', 'color.ui=false', '-c', 'core.quotepath=false', ...$args], $root, $timeout, self::ENV);
    }

    public static function IsRepo(string $root): bool
    {
        return self::Available() && trim(self::Run($root, ['rev-parse', '--is-inside-work-tree'])['out']) === 'true';
    }

    /** Everything the Git tab shows, or ['repo' => false]. */
    public static function Status(string $root): array
    {
        if (!self::Available())
            return ['repo' => false, 'git' => false];
        if (!self::IsRepo($root))
            return ['repo' => false, 'git' => true, 'identity' => self::Identity($root)];
        $r = self::Run($root, ['status', '--porcelain=v2', '--branch', '--untracked-files=all', '-z']);
        $branch = null;
        $upstream = null;
        $ahead = $behind = 0;
        $oid = null;
        $files = [];
        $parts = explode("\0", $r['out']);
        for ($i = 0; $i < count($parts); $i++)
        {
            $line = $parts[$i];
            if ($line === '')
                continue;
            if (str_starts_with($line, '# branch.head '))
                $branch = substr($line, 14);
            elseif (str_starts_with($line, '# branch.oid '))
                $oid = substr($line, 13);
            elseif (str_starts_with($line, '# branch.upstream '))
                $upstream = substr($line, 18);
            elseif (str_starts_with($line, '# branch.ab ') && preg_match('/\+(\d+) -(\d+)/', $line, $m))
                [$ahead, $behind] = [(int)$m[1], (int)$m[2]];
            elseif ($line[0] === '1')
            {
                $f = explode(' ', $line, 9);
                $files[] = self::File($f[8], $f[1]);
            }
            elseif ($line[0] === '2')
            {
                $f = explode(' ', $line, 10);
                $files[] = self::File($f[9], $f[1], $parts[++$i] ?? null);
            }
            elseif ($line[0] === 'u')
            {
                $f = explode(' ', $line, 11);
                $files[] = ['path' => $f[10], 'state' => 'conflict', 'label' => 'Conflict', 'staged' => false, 'from' => null];
            }
            elseif ($line[0] === '?')
                $files[] = ['path' => substr($line, 2), 'state' => 'new', 'label' => 'New', 'staged' => false, 'from' => null];
        }
        usort($files, fn($a, $b) => strcmp($a['path'], $b['path']));
        $remotes = [];
        foreach (explode("\n", trim(self::Run($root, ['remote', '-v'])['out'])) as $l)
            if (preg_match('/^(\S+)\s+(\S+)\s+\(fetch\)$/', $l, $m))
                $remotes[] = ['name' => $m[1], 'url' => $m[2], 'web' => self::WebUrl($m[2])];
        $state = null;
        $gitDir = trim(self::Run($root, ['rev-parse', '--git-dir'])['out']);
        $gitDir = Paths::IsAbsolute($gitDir) ? $gitDir : "$root/$gitDir";
        foreach (['MERGE_HEAD' => 'merging', 'rebase-merge' => 'rebasing', 'rebase-apply' => 'rebasing', 'CHERRY_PICK_HEAD' => 'cherry-picking'] as $f => $what)
            if (file_exists("$gitDir/$f"))
                $state = $what;
        return [
            'repo' => true,
            'git' => true,
            'branch' => $branch === '(detached)' ? null : $branch,
            'detached' => $branch === '(detached)',
            'commit' => $oid === '(initial)' ? null : $oid,
            'upstream' => $upstream,
            'ahead' => $ahead,
            'behind' => $behind,
            'files' => $files,
            'remotes' => $remotes,
            'state' => $state,
            'identity' => self::Identity($root),
        ];
    }

    private static function File(string $path, string $xy, ?string $from = null): array
    {
        $x = $xy[0];
        $y = $xy[1];
        $c = $y !== '.' ? $y : $x;
        [$state, $label] = match ($c)
        {
            'A' => ['added', 'Added'],
            'D' => ['deleted', 'Deleted'],
            'R' => ['renamed', 'Renamed'],
            'C' => ['copied', 'Copied'],
            'T' => ['changed', 'Type changed'],
            default => ['changed', 'Changed'],
        };
        return ['path' => $path, 'state' => $state, 'label' => $label, 'staged' => $x !== '.' && $y === '.', 'from' => $from];
    }

    /** git@github.com:a/b.git / https://github.com/a/b.git → https://github.com/a/b */
    public static function WebUrl(string $url): ?string
    {
        if (preg_match('~^(?:git@|ssh://git@)([\w.\-]+)[:/](.+?)(?:\.git)?/?$~', $url, $m))
            return "https://$m[1]/$m[2]";
        if (preg_match('~^https?://(?:[^@/]+@)?([\w.\-]+)/(.+?)(?:\.git)?/?$~', $url, $m))
            return "https://$m[1]/$m[2]";
        return null;
    }

    public static function Identity(string $root): array
    {
        return [
            'name' => trim(self::Run($root, ['config', 'user.name'])['out']),
            'email' => trim(self::Run($root, ['config', 'user.email'])['out']),
        ];
    }

    public static function SetIdentity(string $root, string $name, string $email): void
    {
        $name = trim($name);
        $email = trim($email);
        if ($name === '' || mb_strlen($name) > 100 || preg_match('/[\x00-\x1F<>]/', $name))
            throw new \InvalidArgumentException('Your name, as it goes on your commits.');
        if (!preg_match('/^[^\s@<>]+@[^\s@<>]+$/', $email))
            throw new \InvalidArgumentException('An email address goes on your commits (GitHub\'s noreply one works: you@users.noreply.github.com).');
        self::Must(self::Run($root, ['config', '--global', 'user.name', $name]));
        self::Must(self::Run($root, ['config', '--global', 'user.email', $email]));
    }

    /** @return list<array{name, current, upstream, remote, date, subject}> local branches, then remote ones */
    public static function Branches(string $root): array
    {
        $r = self::Run($root, ['for-each-ref', '--sort=-committerdate', '--format=%(refname)%09%(refname:short)%09%(HEAD)%09%(upstream:short)%09%(committerdate:relative)%09%(subject)', 'refs/heads', 'refs/remotes']);
        $out = [];
        foreach (explode("\n", trim($r['out'])) as $line)
        {
            $f = explode("\t", $line, 6);
            if (count($f) < 6 || str_ends_with($f[0], '/HEAD'))
                continue;
            $out[] = ['name' => $f[1], 'current' => $f[2] === '*', 'upstream' => $f[3], 'remote' => str_starts_with($f[0], 'refs/remotes/'), 'date' => $f[4], 'subject' => $f[5]];
        }
        return $out;
    }

    /** @return list<array{hash, author, date, subject}> */
    public static function Log(string $root, int $n = 30): array
    {
        $r = self::Run($root, ['log', '-n', (string)$n, '--format=%h%x09%an%x09%ar%x09%s']);
        if ($r['code'] !== 0)
            return [];
        $out = [];
        foreach (explode("\n", trim($r['out'])) as $line)
            if (count($f = explode("\t", $line, 4)) === 4)
                $out[] = ['hash' => $f[0], 'author' => $f[1], 'date' => $f[2], 'subject' => $f[3]];
        return $out;
    }

    /** The changes in one file (a new file: all of it). */
    public static function Diff(string $root, string $path): string
    {
        $full = Projects::Resolve($root, $path) ?? throw new \InvalidArgumentException('That isn\'t in this app.');
        $tracked = self::Run($root, ['ls-files', '--error-unmatch', '--', $path])['code'] === 0;
        if (!$tracked)
            return is_file($full) ? self::Run($root, ['diff', '--no-index', '--', '/dev/null', $path])['out'] : '';
        if (self::Run($root, ['rev-parse', '--verify', '-q', 'HEAD'])['code'] !== 0)
            return self::Run($root, ['diff', '--cached', '--', $path])['out']; // no commits yet
        $out = self::Run($root, ['diff', 'HEAD', '--', $path])['out'];
        return $out !== '' ? $out : self::Run($root, ['diff', '--cached', '--', $path])['out'];
    }

    /** Commits the given files (or every change when $paths is null) with $message. */
    public static function Commit(string $root, string $message, ?array $paths): string
    {
        $message = trim($message);
        if ($message === '')
            throw new \InvalidArgumentException('Say what changed: a commit needs a message.');
        $id = self::Identity($root);
        if ($id['name'] === '' || $id['email'] === '')
            throw new \InvalidArgumentException('Git doesn\'t know who you are yet: set your name and email first.');
        if ($paths === null)
            self::Must(self::Run($root, ['add', '--all']));
        else
        {
            if ($paths === [])
                throw new \InvalidArgumentException('Tick the files to commit.');
            foreach ($paths as $p)
                if (!is_string($p) || $p === '' || Paths::IsAbsolute($p) || str_starts_with($p, '-') || preg_match('~(^|/)\.\.(/|$)~', $p))
                    throw new \InvalidArgumentException('That file isn\'t in this app.');
            // Only these: unstage everything else first, so the commit holds exactly what was ticked.
            if (self::Run($root, ['rev-parse', '--verify', 'HEAD'])['code'] === 0)
                self::Run($root, ['reset', '--quiet']);
            self::Must(self::Run($root, ['add', '--all', '--', ...$paths]));
        }
        $r = self::Must(self::Run($root, ['commit', '-m', $message], 60));
        return trim($r['out']);
    }

    public static function ValidBranch(string $root, string $name): bool
    {
        return $name !== '' && !str_starts_with($name, '-') && self::Run($root, ['check-ref-format', '--branch', $name])['code'] === 0;
    }

    public static function Switch(string $root, string $name, bool $create = false): string
    {
        if (!self::ValidBranch($root, $name))
            throw new \InvalidArgumentException('That isn\'t a name a branch can have (no spaces, no ~ ^ : ? * [ \\).');
        return trim(self::Must(self::Run($root, $create ? ['switch', '-c', $name] : ['switch', $name], 60))['out']);
    }

    public static function DeleteBranch(string $root, string $name, bool $force = false): string
    {
        if (!self::ValidBranch($root, $name))
            throw new \InvalidArgumentException('No such branch.');
        return trim(self::Must(self::Run($root, ['branch', $force ? '-D' : '-d', '--', $name]))['out']);
    }

    /** Throws away the changes to one file (back to the last commit). */
    /**
     * One file back to how the last commit has it (staged or not). A file that isn't in any commit (new, staged or not)
     * is never "restored" (restore --source=HEAD would delete it): it's deleted only when asked with $deleteNew.
     */
    public static function Discard(string $root, string $path, bool $deleteNew = false): void
    {
        if (Projects::Resolve($root, $path) === null)
            throw new \InvalidArgumentException('That isn\'t in this app.');
        if (self::Run($root, ['cat-file', '-e', "HEAD:$path"])['code'] !== 0)
        {
            if (!$deleteNew)
                throw new \InvalidArgumentException('That\'s a new file, in no commit yet: delete it instead.');
            self::Run($root, ['reset', '-q', '--', $path]);
            self::Must(self::Run($root, ['clean', '-q', '-f', '--', $path]));
            if (is_file("$root/$path"))
                throw new \RuntimeException("$path couldn't be deleted.");
            return;
        }
        self::Must(self::Run($root, ['restore', '--staged', '--worktree', '--source=HEAD', '--', $path]));
    }

    /**
     * Every change since the last commit thrown away at once: tracked files back to HEAD (staged or not, deleted ones
     * back, conflicts ended); new files too when $newFiles, never ignored ones (vendor/, build/: clean without -x).
     * Unstaging first then checking out keeps a new file someone only staged as a new file (reset --hard and restore
     * --source=HEAD delete it). Says what it did.
     */
    public static function DiscardAll(string $root, bool $newFiles): string
    {
        $files = self::Status($root)['files'] ?? [];
        if (!$files)
            return 'Nothing to throw away: everything is as it was at the last commit.';
        $new = count(array_filter($files, fn($f) => $f['state'] === 'new' || $f['state'] === 'added'));
        $changed = count($files) - $new;
        self::Must(self::Run($root, ['reset', '-q', '--', '.']));
        foreach (['merge', 'cherry-pick', 'revert'] as $going) // one under way is off too (--quit is quiet when there is none)
            self::Run($root, [$going, '--quit']);
        if ($changed > 0)
            self::Must(self::Run($root, ['checkout', '-q', '--', '.']));
        if ($new > 0 && $newFiles)
            self::Must(self::Run($root, ['clean', '-q', '-f', '-d']));
        $said = [];
        if ($changed > 0)
            $said[] = "threw away the changes to $changed file" . ($changed === 1 ? '' : 's');
        if ($new > 0)
            $said[] = $newFiles ? "deleted $new new file" . ($new === 1 ? '' : 's') : "kept $new new file" . ($new === 1 ? '' : 's');
        return ucfirst(implode(' and ', $said)) . '.';
    }

    public static function Init(string $root): void
    {
        self::Must(self::Run($root, ['init', '-b', 'main']));
        if (!is_file("$root/.gitignore"))
            file_put_contents("$root/.gitignore", "/vendor/\n/build/\n/dist/\n/storage/\n");
    }

    /**
     * Where a repository stands against its upstream as of its last fetch (no network): state none (not a repository),
     * local (no upstream), current, behind, ahead or diverged; plus ahead/behind counts, whether files changed, and the
     * newest tag with the commits after it (`unreleased`: null = no tag).
     */
    public static function Sync(string $root): array
    {
        if (!is_dir("$root/.git") && !is_file("$root/.git"))
            return ['state' => 'none'];
        $r = self::Run($root, ['status', '--porcelain=v2', '--branch', '--untracked-files=normal'], 10);
        if ($r['code'] !== 0)
            return ['state' => 'none'];
        $upstream = null;
        $ahead = $behind = 0;
        $changed = false;
        $branch = null;
        foreach (explode("\n", $r['out']) as $line)
        {
            if (str_starts_with($line, '# branch.head '))
                $branch = substr($line, 14);
            elseif (str_starts_with($line, '# branch.upstream '))
                $upstream = substr($line, 18);
            elseif (str_starts_with($line, '# branch.ab ') && preg_match('/\+(\d+) -(\d+)/', $line, $m))
                [$ahead, $behind] = [(int)$m[1], (int)$m[2]];
            elseif ($line !== '' && $line[0] !== '#')
                $changed = true;
        }
        $state = $upstream === null ? 'local' : ($ahead && $behind ? 'diverged' : ($behind ? 'behind' : ($ahead ? 'ahead' : 'current')));
        $fetched = @filemtime(self::GitDir($root) . '/FETCH_HEAD') ?: null;
        // Released = the newest tag reachable from here; unreleased = commits after it (null = no tags: not released yet).
        $tag = null;
        $unreleased = null;
        $t = self::Run($root, ['describe', '--tags', '--abbrev=0'], 10);
        if ($t['code'] === 0 && ($tag = trim($t['out'])) !== '')
        {
            $c = self::Run($root, ['rev-list', '--count', "$tag..HEAD"], 10);
            $unreleased = $c['code'] === 0 ? (int)trim($c['out']) : null;
        }
        else
            $tag = null;
        return ['state' => $state, 'ahead' => $ahead, 'behind' => $behind, 'changed' => $changed, 'branch' => $branch === '(detached)' ? null : $branch, 'upstream' => $upstream, 'fetched' => $fetched,
            'tag' => $tag, 'unreleased' => $unreleased];
    }

    private static function GitDir(string $root): string
    {
        if (is_dir("$root/.git"))
            return "$root/.git";
        // A worktree or submodule: .git is a file naming the folder.
        $line = trim((string)@file_get_contents("$root/.git"));
        $dir = str_starts_with($line, 'gitdir: ') ? substr($line, 8) : '';
        return $dir !== '' && !Paths::IsAbsolute($dir) ? "$root/$dir" : $dir;
    }

    // region jobs (they talk to the remote)

    /** Fetch all: every repository with a remote, one after another; one that fails doesn't stop the rest. */
    public static function FetchAllSteps(array $projects): array
    {
        $steps = [];
        foreach ($projects as $root => $name)
            if (self::Sync($root)['state'] !== 'none' && trim(self::Run($root, ['remote'])['out']) !== '')
                $steps[] = ['label' => "git fetch: $name", 'argv' => ['git', 'fetch', '--all', '--prune'], 'cwd' => $root, 'keep_going' => true];
        return $steps;
    }

    /**
     * Pull all: every repository whose branch follows one, fast-forward only (one with commits of its own isn't merged
     * behind your back: pull it on its own page). Up to date ones are fetched too, so they come out current.
     */
    public static function PullAllSteps(array $projects): array
    {
        $steps = [];
        foreach ($projects as $root => $name)
        {
            $s = self::Sync($root);
            if (in_array($s['state'], ['current', 'behind', 'ahead', 'diverged'], true))
                $steps[] = ['label' => "git pull: $name", 'argv' => ['git', 'pull', '--ff-only', '--no-edit'], 'cwd' => $root, 'keep_going' => true];
        }
        return $steps;
    }

    public static function PullSteps(string $root): array
    {
        return [['label' => 'git pull', 'argv' => ['git', 'pull', '--no-edit', '--no-rebase'], 'cwd' => $root]];
    }

    public static function FetchSteps(string $root): array
    {
        return [['label' => 'git fetch', 'argv' => ['git', 'fetch', '--all', '--prune'], 'cwd' => $root]];
    }

    public static function PushSteps(string $root): array
    {
        $s = self::Status($root);
        if (!$s['repo'] || $s['branch'] === null)
            throw new \InvalidArgumentException('Switch to a branch first.');
        if ($s['remotes'] === [])
            throw new \InvalidArgumentException('There\'s nowhere to push to yet: publish it on GitHub first.');
        $argv = $s['upstream'] ? ['git', 'push'] : ['git', 'push', '--set-upstream', $s['remotes'][0]['name'], $s['branch']];
        return [['label' => implode(' ', $argv), 'argv' => $argv, 'cwd' => $root]];
    }

    // endregion

    private static function Must(array $r): array
    {
        if ($r['code'] !== 0)
            throw new \RuntimeException(trim($r['out']) ?: 'Git said no.');
        return $r;
    }
}
