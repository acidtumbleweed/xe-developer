<?php

namespace XeDeveloper;

/**
 * What's happening on GitHub across all your repositories in one place: workflow runs (running, queued, the recent
 * ones), open pull requests with their checks, and the workflows you can start by hand. Everything is read through
 * gh (signed in on the GitHub page) with conditional requests: an answer that hasn't changed is a 304, which costs
 * nothing of GitHub's rate limit, so the page can ask every half minute. All repositories are asked at the same time.
 *
 * The repositories are your apps with a GitHub remote, plus any you add (setting activity_repos). Actions (re-run,
 * cancel, merge, start a workflow) are gh commands too: argument lists, never a shell.
 */
final class Activity
{
    public const RUNS_PER_REPO = 8;
    public const MAX_REPOS = 40;
    public const MAX_LOG = 200000;
    public const EVERY = 30;
    public const ENV = ['GH_PROMPT_DISABLED' => '1', 'GH_NO_UPDATE_NOTIFIER' => '1', 'NO_COLOR' => '1'];

    /** For tests: replaces every gh call (argv list => ['code' => int, 'out' => string]). */
    public static ?\Closure $gh = null;

    public function __construct(private Store $store, private string $cacheDir)
    {
    }

    // region repositories

    /** owner/repo from a GitHub web address (https://github.com/owner/repo[.git]), else null. */
    public static function RepoOf(?string $web): ?string
    {
        if ($web === null || !preg_match('~^https://github\.com/([\w.\-]+)/([\w.\-]+?)(?:\.git)?/?$~i', $web, $m))
            return null;
        return "$m[1]/$m[2]";
    }

    public static function ValidRepo(string $repo): bool
    {
        return (bool)preg_match('~^[\w.\-]{1,100}/[\w.\-]{1,100}$~', $repo) && !str_contains($repo, '..');
    }

    /**
     * The repositories watched: every app on your list with a GitHub remote (project = its folder), then the ones you
     * added by name. One entry per repository (an app cloned twice counts once).
     * @return list<array{repo: string, project: ?string, name: string, added: bool}>
     */
    public function Repos(): array
    {
        $out = [];
        if (Git::Available())
            foreach ($this->store->Projects() as $p)
            {
                if (!is_dir($p) || !Git::IsRepo($p))
                    continue;
                foreach (Git::Status($p)['remotes'] as $r)
                {
                    $repo = self::RepoOf($r['web'] ?? null);
                    if ($repo === null || isset($out[strtolower($repo)]))
                        continue;
                    $info = Projects::Inspect($p);
                    $name = (string)($info['name'] ?? basename($p));
                    $out[strtolower($repo)] = ['repo' => $repo, 'project' => $p, 'name' => str_contains($name, '/') ? substr(strrchr($name, '/'), 1) : $name, 'added' => false];
                    break;
                }
            }
        foreach ($this->Added() as $repo)
            if (!isset($out[strtolower($repo)]))
                $out[strtolower($repo)] = ['repo' => $repo, 'project' => null, 'name' => substr(strrchr($repo, '/'), 1), 'added' => true];
        usort($out, fn($a, $b) => strnatcasecmp($a['repo'], $b['repo']));
        return array_slice(array_values($out), 0, self::MAX_REPOS);
    }

    /** @return list<string> */
    public function Added(): array
    {
        $list = $this->store->Get('activity_repos', []);
        return is_array($list) ? array_values(array_filter($list, fn($r) => is_string($r) && self::ValidRepo($r))) : [];
    }

    public function Add(string $repo): void
    {
        $repo = trim($repo);
        if (preg_match('~^https://github\.com/~i', $repo))
            $repo = self::RepoOf($repo) ?? $repo;
        if (!self::ValidRepo($repo))
            throw new \InvalidArgumentException('A repository is owner/name (or its GitHub address).');
        $list = $this->Added();
        foreach ($list as $have)
            if (strcasecmp($have, $repo) === 0)
                return;
        if (count($list) >= self::MAX_REPOS)
            throw new \InvalidArgumentException('That\'s enough repositories to watch (' . self::MAX_REPOS . ').');
        $list[] = $repo;
        $this->store->Set('activity_repos', $list);
    }

    public function Remove(string $repo): void
    {
        $this->store->Set('activity_repos', array_values(array_filter($this->Added(), fn($r) => strcasecmp($r, $repo) !== 0)) ?: null);
    }

    // endregion

    // region asking GitHub

    /** @return array{code: int, out: string} */
    private static function Gh(array $args, int $timeout = 40): array
    {
        if (self::$gh !== null)
            return (self::$gh)(['gh', ...$args]) + ['out' => ''];
        return Proc::Run(['gh', ...$args], null, $timeout, self::ENV);
    }

    /** @return list<array{code: int, out: string}> */
    private static function GhMany(array $argss, int $timeout = 40): array
    {
        if (self::$gh !== null)
            return array_map(fn($args) => (self::$gh)(['gh', ...$args]) + ['out' => ''], $argss);
        return Proc::RunMany(array_map(fn($args) => ['gh', ...$args], $argss), $timeout, self::ENV);
    }

    /** The gh api call for a path, with the ETag of the last answer so an unchanged one comes back as a 304. */
    private function Request(string $path, array $cached): array
    {
        $args = ['api', '-i', '-H', 'Accept: application/vnd.github+json'];
        if (($cached['etag'] ?? '') !== '')
            array_push($args, '-H', 'If-None-Match: ' . $cached['etag']);
        $args[] = $path;
        return $args;
    }

    private function CacheFile(string $path): string
    {
        return $this->cacheDir . '/activity-' . substr(sha1($path), 0, 20) . '.json';
    }

    private function Cached(string $path): array
    {
        $raw = @file_get_contents($this->CacheFile($path));
        $data = $raw === false ? null : json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    /**
     * Reads one `gh api -i` answer: ['status' => int, 'etag', 'body' (decoded JSON, or null), 'remaining', 'reset',
     * 'message' (the API's, on an error)].
     */
    public static function Parse(string $out): array
    {
        $r = ['status' => 0, 'etag' => '', 'body' => null, 'remaining' => null, 'reset' => null, 'message' => ''];
        $out = ltrim($out);
        if (!preg_match('~^HTTP/[\d.]+ (\d{3})~', $out, $m))
        {
            // No status line: gh itself failed (not signed in, no network).
            $r['message'] = GitHub::Problem($out);
            return $r;
        }
        $r['status'] = (int)$m[1];
        $split = preg_split("/\r?\n\r?\n/", $out, 2);
        $headers = $split[0];
        $body = trim($split[1] ?? '');
        // gh prints the body, then its own "gh: …" line on an error: keep the JSON part.
        if (preg_match('/^(\{.*\}|\[.*\])\s*(?:gh: .*)?$/s', $body, $bm))
            $body = $bm[1];
        foreach (explode("\n", $headers) as $line)
            if (preg_match('/^([\w\-]+):\s*(.*?)\r?$/', $line, $h))
            {
                $name = strtolower($h[1]);
                if ($name === 'etag')
                    $r['etag'] = $h[2];
                elseif ($name === 'x-ratelimit-remaining')
                    $r['remaining'] = (int)$h[2];
                elseif ($name === 'x-ratelimit-reset')
                    $r['reset'] = (int)$h[2];
            }
        if ($body !== '')
        {
            $decoded = json_decode($body, true);
            if (is_array($decoded))
                $r['body'] = $decoded;
            if ($r['status'] >= 400)
                $r['message'] = is_array($decoded) ? (string)($decoded['message'] ?? '') : '';
        }
        if ($r['status'] >= 400 && $r['message'] === '')
            $r['message'] = "HTTP {$r['status']}";
        return $r;
    }

    /**
     * Asks GitHub for every path at once. Each result: ['body' => array|null, 'error' => string, 'cached' => bool].
     * An unchanged answer (304) is the one kept from last time; a good answer is kept for next time. Rate limit
     * figures go in $this->rate.
     * @param list<string> $paths
     * @return list<array{body: ?array, error: string, cached: bool}>
     */
    private array $rate = ['remaining' => null, 'reset' => null];

    private function Fetch(array $paths): array
    {
        $cached = array_map(fn($p) => $this->Cached($p), $paths);
        $answers = self::GhMany(array_map(fn($p, $c) => $this->Request($p, $c), $paths, $cached));
        $out = [];
        foreach ($paths as $i => $path)
        {
            $r = self::Parse($answers[$i]['out']);
            if ($r['remaining'] !== null && ($this->rate['remaining'] === null || $r['remaining'] < $this->rate['remaining']))
                $this->rate = ['remaining' => $r['remaining'], 'reset' => $r['reset']];
            if ($r['status'] === 304 && isset($cached[$i]['body']))
                $out[] = ['body' => $cached[$i]['body'], 'error' => '', 'cached' => true];
            elseif ($r['status'] >= 200 && $r['status'] < 300 && $r['body'] !== null)
            {
                @mkdir($this->cacheDir, 0775, true);
                @file_put_contents($this->CacheFile($path), json_encode(['etag' => $r['etag'], 'body' => $r['body'], 'at' => time()], JSON_UNESCAPED_SLASHES));
                $out[] = ['body' => $r['body'], 'error' => '', 'cached' => false];
            }
            else
                $out[] = ['body' => isset($cached[$i]['body']) ? $cached[$i]['body'] : null, 'error' => $r['message'] ?: GitHub::Problem($answers[$i]['out']), 'cached' => isset($cached[$i]['body'])];
        }
        return $out;
    }

    // endregion

    // region the snapshot

    /**
     * Everything the Activity page shows: the repositories, the runs in progress across them, the recent runs and the
     * open pull requests (with their checks), when it was checked and how many requests GitHub still allows. Problems
     * per repository ("Not Found" for one you can't reach) don't stop the others.
     */
    public function Snapshot(): array
    {
        $repos = $this->Repos();
        $out = ['repos' => $repos, 'running' => [], 'runs' => [], 'pulls' => [], 'problems' => [], 'checked' => time(), 'rate' => null, 'signedIn' => true];
        if (!$repos)
            return $out;
        if (!GitHub::Installed() && self::$gh === null)
            return ['signedIn' => false, 'error' => 'The GitHub CLI (gh) isn\'t installed: see the GitHub page.'] + $out;
        $paths = [];
        foreach ($repos as $r)
        {
            $paths[] = "repos/{$r['repo']}/actions/runs?per_page=" . self::RUNS_PER_REPO;
            $paths[] = "repos/{$r['repo']}/pulls?state=open&per_page=30";
        }
        $answers = $this->Fetch($paths);
        $pulls = [];
        foreach ($repos as $i => $r)
        {
            [$runs, $prs] = [$answers[2 * $i], $answers[2 * $i + 1]];
            if ($runs['error'] !== '' && $runs['body'] === null)
            {
                $out['problems'][] = ['repo' => $r['repo'], 'error' => $runs['error']];
                if (preg_match('/not logged|auth login|authentication/i', $runs['error']))
                    $out['signedIn'] = false;
                continue;
            }
            foreach ((array)($runs['body']['workflow_runs'] ?? []) as $run)
            {
                $row = self::Run($r['repo'], $run);
                $out['runs'][] = $row;
                if ($row['active'])
                    $out['running'][] = $row;
            }
            foreach ((array)($prs['body'] ?? []) as $pr)
                if (is_array($pr) && isset($pr['number']))
                    $pulls[] = self::Pull($r['repo'], $pr);
        }
        // Each pull request's checks: one more call per open pull request (cached the same way).
        if ($pulls)
        {
            $checks = $this->Fetch(array_map(fn($p) => "repos/{$p['repo']}/commits/{$p['sha']}/check-runs?per_page=50", $pulls));
            foreach ($pulls as $i => &$p)
                $p['checks'] = self::Checks($checks[$i]['body']);
            unset($p);
        }
        usort($out['running'], fn($a, $b) => strcmp($b['started'], $a['started']));
        usort($out['runs'], fn($a, $b) => strcmp($b['started'], $a['started']));
        usort($pulls, fn($a, $b) => strcmp($b['updated'], $a['updated']));
        $out['pulls'] = $pulls;
        $out['rate'] = $this->rate['remaining'] === null ? null : $this->rate;
        $out['signedIn'] = $out['signedIn'] && (count($out['problems']) < count($repos) || !$out['problems']);
        return $out;
    }

    /** One workflow run, the way the page shows it. */
    public static function Run(string $repo, array $run): array
    {
        $status = (string)($run['status'] ?? '');
        $conclusion = (string)($run['conclusion'] ?? '');
        $started = (string)($run['run_started_at'] ?? $run['created_at'] ?? '');
        $updated = (string)($run['updated_at'] ?? '');
        $done = $status === 'completed';
        $seconds = $started !== '' && $updated !== '' && $done ? max(0, strtotime($updated) - strtotime($started)) : ($started !== '' ? max(0, time() - strtotime($started)) : 0);
        return [
            'repo' => $repo,
            'id' => (int)($run['id'] ?? 0),
            'name' => (string)($run['name'] ?? ''),
            'title' => (string)($run['display_title'] ?? ''),
            'status' => $status,
            'conclusion' => $conclusion,
            // what the row says: running, queued, success, failure, cancelled, skipped, …
            'state' => $done ? ($conclusion ?: 'completed') : ($status === 'in_progress' ? 'running' : ($status ?: 'queued')),
            'active' => !$done,
            'event' => (string)($run['event'] ?? ''),
            'branch' => (string)($run['head_branch'] ?? ''),
            'number' => (int)($run['run_number'] ?? 0),
            'attempt' => (int)($run['run_attempt'] ?? 1),
            'started' => $started,
            'updated' => $updated,
            'seconds' => $seconds,
            'url' => (string)($run['html_url'] ?? ''),
            'actor' => (string)($run['actor']['login'] ?? $run['triggering_actor']['login'] ?? ''),
            'workflow' => basename((string)($run['path'] ?? '')),
        ];
    }

    /** One open pull request (its checks are filled in afterwards). */
    public static function Pull(string $repo, array $pr): array
    {
        return [
            'repo' => $repo,
            'number' => (int)$pr['number'],
            'title' => (string)($pr['title'] ?? ''),
            'draft' => (bool)($pr['draft'] ?? false),
            'author' => (string)($pr['user']['login'] ?? ''),
            'head' => (string)($pr['head']['ref'] ?? ''),
            'base' => (string)($pr['base']['ref'] ?? ''),
            'sha' => (string)($pr['head']['sha'] ?? ''),
            'updated' => (string)($pr['updated_at'] ?? ''),
            'url' => (string)($pr['html_url'] ?? ''),
            'checks' => ['state' => 'none', 'total' => 0, 'failed' => [], 'pending' => 0],
        ];
    }

    /** The checks on a commit, summed up: success | failure | pending | none, with the failed ones' names. */
    public static function Checks(?array $body): array
    {
        $runs = (array)($body['check_runs'] ?? []);
        $out = ['state' => 'none', 'total' => count($runs), 'failed' => [], 'pending' => 0];
        foreach ($runs as $c)
        {
            if (($c['status'] ?? '') !== 'completed')
                $out['pending']++;
            elseif (in_array($c['conclusion'] ?? '', ['failure', 'timed_out', 'cancelled', 'action_required', 'startup_failure'], true))
                $out['failed'][] = (string)($c['name'] ?? '');
        }
        if ($out['total'] > 0)
            $out['state'] = $out['failed'] ? 'failure' : ($out['pending'] ? 'pending' : 'success');
        return $out;
    }

    /** A run's jobs with their steps (asked when a run is opened on the page). */
    public function Jobs(string $repo, int $run): array
    {
        self::Need($repo, $run);
        [$a] = $this->Fetch(["repos/$repo/actions/runs/$run/jobs?per_page=50"]);
        if ($a['body'] === null)
            throw new \RuntimeException($a['error'] ?: 'GitHub didn\'t answer.');
        $jobs = [];
        foreach ((array)($a['body']['jobs'] ?? []) as $j)
        {
            $steps = [];
            foreach ((array)($j['steps'] ?? []) as $s)
                $steps[] = ['name' => (string)($s['name'] ?? ''), 'status' => (string)($s['status'] ?? ''), 'conclusion' => (string)($s['conclusion'] ?? ''),
                    'seconds' => isset($s['started_at'], $s['completed_at']) ? max(0, strtotime($s['completed_at']) - strtotime($s['started_at'])) : null];
            $jobs[] = ['id' => (int)($j['id'] ?? 0), 'name' => (string)($j['name'] ?? ''), 'status' => (string)($j['status'] ?? ''), 'conclusion' => (string)($j['conclusion'] ?? ''),
                'url' => (string)($j['html_url'] ?? ''), 'runner' => (string)($j['runner_name'] ?? ''), 'steps' => $steps,
                'seconds' => isset($j['started_at'], $j['completed_at']) ? max(0, strtotime($j['completed_at']) - strtotime($j['started_at'])) : null];
        }
        return $jobs;
    }

    /** A finished run's log (the failed steps only, or all of it), cut to the last MAX_LOG bytes. */
    public function Log(string $repo, int $run, bool $failedOnly): string
    {
        self::Need($repo, $run);
        $r = self::Gh(['run', 'view', (string)$run, '-R', $repo, $failedOnly ? '--log-failed' : '--log'], 90);
        if ($r['code'] !== 0 && trim($r['out']) === '')
            throw new \RuntimeException('The log isn\'t available (a run still going has no log yet).');
        if ($r['code'] !== 0 && preg_match('/still in progress|not completed|run is in progress/i', $r['out']))
            throw new \RuntimeException('The run is still going: its log comes once it\'s finished.');
        $out = $r['out'];
        if ($failedOnly && trim($out) === '')
            $out = 'No failed steps in this run.';
        return strlen($out) > self::MAX_LOG ? "… (the first part is left out)\n" . substr($out, -self::MAX_LOG) : $out;
    }

    // endregion

    // region actions

    private static function Need(string $repo, int $id = 1): void
    {
        if (!self::ValidRepo($repo))
            throw new \InvalidArgumentException('Which repository? (owner/name)');
        if ($id <= 0)
            throw new \InvalidArgumentException('Which one? (its number is missing)');
    }

    /** The result of a gh command: what it printed, or the problem as an exception. */
    private static function Done(array $r): string
    {
        if ($r['code'] !== 0)
            throw new \RuntimeException(GitHub::Problem($r['out']));
        return trim($r['out']);
    }

    public function Rerun(string $repo, int $run, bool $failedOnly): string
    {
        self::Need($repo, $run);
        $args = ['run', 'rerun', (string)$run, '-R', $repo];
        if ($failedOnly)
            $args[] = '--failed';
        return self::Done(self::Gh($args)) ?: 'Started again.';
    }

    public function Cancel(string $repo, int $run): string
    {
        self::Need($repo, $run);
        return self::Done(self::Gh(['run', 'cancel', (string)$run, '-R', $repo])) ?: 'Cancelled.';
    }

    public const MERGE = ['squash', 'merge', 'rebase'];

    public function Merge(string $repo, int $number, string $method, bool $deleteBranch): string
    {
        self::Need($repo, $number);
        if (!in_array($method, self::MERGE, true))
            throw new \InvalidArgumentException('Merge how? squash, merge or rebase.');
        $args = ['pr', 'merge', (string)$number, '-R', $repo, "--$method"];
        if ($deleteBranch)
            $args[] = '--delete-branch';
        return self::Done(self::Gh($args, 90)) ?: 'Merged.';
    }

    public function Close(string $repo, int $number): string
    {
        self::Need($repo, $number);
        return self::Done(self::Gh(['pr', 'close', (string)$number, '-R', $repo])) ?: 'Closed.';
    }

    /**
     * A repository's workflows, each with whether it can be started by hand and the inputs it asks for (read from the
     * workflow file: the local checkout's when the repository is one of your apps, else GitHub's copy), and the
     * repository's default branch.
     */
    public function Workflows(string $repo): array
    {
        self::Need($repo);
        [$info, $list] = $this->Fetch(["repos/$repo", "repos/$repo/actions/workflows?per_page=100"]);
        if ($list['body'] === null)
            throw new \RuntimeException($list['error'] ?: 'GitHub didn\'t answer.');
        $project = null;
        foreach ($this->Repos() as $r)
            if (strcasecmp($r['repo'], $repo) === 0)
                $project = $r['project'];
        $workflows = [];
        $remote = [];
        foreach ((array)($list['body']['workflows'] ?? []) as $w)
        {
            $path = (string)($w['path'] ?? '');
            if (!preg_match('~^\.github/workflows/([\w.\-]+\.ya?ml)$~', $path, $m) || ($w['state'] ?? '') !== 'active')
                continue;
            $row = ['id' => (int)$w['id'], 'name' => (string)($w['name'] ?? $m[1]), 'file' => $m[1], 'path' => $path, 'dispatch' => false, 'inputs' => []];
            $yaml = $project !== null && is_file("$project/$path") ? (string)@file_get_contents("$project/$path") : null;
            if ($yaml === null)
                $remote[count($workflows)] = $path;
            else
                $row = array_merge($row, self::Dispatch($yaml));
            $workflows[] = $row;
        }
        if ($remote)
        {
            $files = $this->Fetch(array_map(fn($p) => "repos/$repo/contents/$p", $remote));
            foreach (array_keys($remote) as $n => $i)
            {
                $b = $files[$n]['body'];
                $yaml = is_array($b) && ($b['encoding'] ?? '') === 'base64' ? (string)base64_decode(str_replace("\n", '', (string)$b['content']), true) : '';
                $workflows[$i] = array_merge($workflows[$i], self::Dispatch($yaml));
            }
        }
        return ['repo' => $repo, 'branch' => (string)($info['body']['default_branch'] ?? 'main'), 'workflows' => $workflows];
    }

    /**
     * Whether a workflow file has `on: workflow_dispatch`, and its inputs: a small reading of that part of the YAML
     * (indentation-based; description, required, default, type and options per input).
     * @return array{dispatch: bool, inputs: list<array{name: string, description: string, required: bool, default: string, type: string, options: list<string>}>}
     */
    public static function Dispatch(string $yaml): array
    {
        $out = ['dispatch' => false, 'inputs' => []];
        $lines = preg_split('/\r?\n/', $yaml) ?: [];
        // `on: [push, workflow_dispatch]` or `on: workflow_dispatch`
        foreach ($lines as $line)
            if (preg_match('/^(?:on|"on"|\'on\'):\s*(.+?)\s*$/', $line, $m) && preg_match('/\bworkflow_dispatch\b/', $m[1]))
            {
                $out['dispatch'] = true;
                return $out;
            }
        $indentOf = fn(string $l) => strlen($l) - strlen(ltrim($l, ' '));
        $n = count($lines);
        $onAt = null;
        foreach ($lines as $i => $line)
            if (preg_match('/^(?:on|"on"|\'on\'):\s*$/', $line))
                $onAt = $i;
        if ($onAt === null)
            return $out;
        // the workflow_dispatch key under on:
        $wdAt = null;
        for ($i = $onAt + 1; $i < $n; $i++)
        {
            $l = $lines[$i];
            if (trim($l) === '' || ltrim($l)[0] === '#')
                continue;
            if ($indentOf($l) === 0)
                break;
            if (preg_match('/^\s+workflow_dispatch:\s*(?:\{\s*\})?\s*$/', $l))
            {
                $wdAt = $i;
                break;
            }
        }
        if ($wdAt === null)
            return $out;
        $out['dispatch'] = true;
        $wdIndent = $indentOf($lines[$wdAt]);
        $inputsAt = null;
        for ($i = $wdAt + 1; $i < $n; $i++)
        {
            $l = $lines[$i];
            if (trim($l) === '' || ltrim($l)[0] === '#')
                continue;
            if ($indentOf($l) <= $wdIndent)
                break;
            if (preg_match('/^\s+inputs:\s*$/', $l))
            {
                $inputsAt = $i;
                break;
            }
        }
        if ($inputsAt === null)
            return $out;
        $inputsIndent = $indentOf($lines[$inputsAt]);
        $nameIndent = null;
        $current = null;
        $unquote = function (string $v): string {
            $v = trim($v);
            if (preg_match('/^"(.*)"$/s', $v, $m))
                return stripcslashes($m[1]);
            if (preg_match("/^'(.*)'$/s", $v, $m))
                return str_replace("''", "'", $m[1]);
            return preg_replace('/\s+#.*$/', '', $v) ?? $v;
        };
        for ($i = $inputsAt + 1; $i < $n; $i++)
        {
            $l = $lines[$i];
            if (trim($l) === '' || ltrim($l)[0] === '#')
                continue;
            $ind = $indentOf($l);
            if ($ind <= $inputsIndent)
                break;
            $nameIndent ??= $ind;
            if ($ind === $nameIndent && preg_match('/^\s+([\w.\-]+):\s*$/', $l, $m))
            {
                if ($current !== null)
                    $out['inputs'][] = $current;
                $current = ['name' => $m[1], 'description' => '', 'required' => false, 'default' => '', 'type' => 'string', 'options' => []];
            }
            elseif ($current !== null && $ind > $nameIndent && preg_match('/^\s+([\w\-]+):\s*(.*)$/', $l, $m))
            {
                $v = $unquote($m[2]);
                switch ($m[1])
                {
                    case 'description': $current['description'] = $v; break;
                    case 'required': $current['required'] = in_array(strtolower($v), ['true', 'yes'], true); break;
                    case 'default': $current['default'] = $v; break;
                    case 'type': $current['type'] = in_array($v, ['string', 'boolean', 'choice', 'number', 'environment'], true) ? $v : 'string'; break;
                    case 'options':
                        if (preg_match('/^\[(.*)\]$/', $v, $o))
                            $current['options'] = array_values(array_filter(array_map(fn($x) => $unquote($x), explode(',', $o[1])), fn($x) => $x !== ''));
                        else
                            for ($j = $i + 1; $j < $n && preg_match('/^\s+-\s*(.+?)\s*$/', $lines[$j], $o) && $indentOf($lines[$j]) > $ind; $j++)
                                $current['options'][] = $unquote($o[1]);
                        break;
                }
            }
        }
        if ($current !== null)
            $out['inputs'][] = $current;
        return $out;
    }

    /** Starts a workflow (`gh workflow run`) on a branch with the inputs given; unknown inputs are left out. */
    public function Start(string $repo, string $file, string $ref, array $inputs): string
    {
        self::Need($repo);
        if (!preg_match('~^[\w.\-]+\.ya?ml$~', $file))
            throw new \InvalidArgumentException('Which workflow? (its file name)');
        if (!preg_match('#^[\w][\w./\-]{0,200}$#', $ref) || str_contains($ref, '..'))
            throw new \InvalidArgumentException('Which branch or tag?');
        $known = null;
        foreach ($this->Workflows($repo)['workflows'] as $w)
            if ($w['file'] === $file)
                $known = $w;
        if ($known === null)
            throw new \InvalidArgumentException("$repo has no workflow $file.");
        if (!$known['dispatch'])
            throw new \InvalidArgumentException("{$known['name']} can't be started by hand (no workflow_dispatch).");
        $args = ['workflow', 'run', $file, '-R', $repo, '--ref', $ref];
        foreach ($known['inputs'] as $in)
        {
            if (!array_key_exists($in['name'], $inputs))
            {
                if ($in['required'] && $in['default'] === '')
                    throw new \InvalidArgumentException("{$in['name']} is required.");
                continue;
            }
            $v = $inputs[$in['name']];
            $v = is_bool($v) ? ($v ? 'true' : 'false') : trim((string)(is_scalar($v) ? $v : ''));
            if ($in['type'] === 'boolean' && !in_array($v, ['true', 'false'], true))
                $v = $v !== '' && $v !== '0' ? 'true' : 'false';
            if ($in['type'] === 'choice' && $in['options'] && !in_array($v, $in['options'], true))
                throw new \InvalidArgumentException("{$in['name']}: choose one of " . implode(', ', $in['options']) . '.');
            if ($in['required'] && $v === '')
                throw new \InvalidArgumentException("{$in['name']} is required.");
            array_push($args, '-f', "{$in['name']}=$v");
        }
        return self::Done(self::Gh($args)) ?: "Started {$known['name']} on $ref.";
    }

    // endregion

    // region branches

    public const BRANCHES_PER_REPO = 100;
    /** How many branches without a pull request are compared with the default branch per repository, at most. */
    public const COMPARES_PER_REPO = 30;

    /** A branch or tag name as it may appear in a gh api path. */
    public static function ValidRef(string $ref): bool
    {
        return (bool)preg_match('#^[\w][\w./\-]{0,200}$#', $ref) && !str_contains($ref, '..') && !str_ends_with($ref, '.lock') && !str_ends_with($ref, '/');
    }

    /**
     * Branches that can go, repository by repository: not the default branch, not protected, no open pull request,
     * and either left by a pull request that was merged (`merged`) or closed without merging (`closed`), or holding
     * nothing the default branch hasn't got (`behind`). Branches with work of their own are only counted (`other`).
     * Each repository also says whether GitHub deletes a merged pull request's branch by itself (`autoDelete`).
     *
     * @return array{repos: list<array{repo: string, name: string, default: string, autoDelete: ?bool, branches: list<array>, other: int, error: string}>, total: int, checked: int, rate: ?array}
     */
    public function Branches(): array
    {
        $repos = $this->Repos();
        $out = ['repos' => [], 'total' => 0, 'checked' => time(), 'rate' => null];
        if (!$repos)
            return $out;
        if (!GitHub::Installed() && self::$gh === null)
            throw new \RuntimeException('The GitHub CLI (gh) isn\'t installed: see the GitHub page.');
        // The branches people have checked out in their apps: offered, but not ticked.
        $checkedOut = [];
        foreach ($repos as $r)
            if ($r['project'] !== null && Git::Available())
                $checkedOut[strtolower($r['repo'])] = (string)(Git::Status($r['project'])['branch'] ?? '');
        $paths = [];
        foreach ($repos as $r)
        {
            $paths[] = "repos/{$r['repo']}";
            $paths[] = "repos/{$r['repo']}/branches?per_page=" . self::BRANCHES_PER_REPO;
            $paths[] = "repos/{$r['repo']}/pulls?state=open&per_page=30";
            $paths[] = "repos/{$r['repo']}/pulls?state=closed&sort=updated&direction=desc&per_page=100";
        }
        $answers = $this->Fetch($paths);
        $compares = [];   // [repo index, branch name, path]
        foreach ($repos as $i => $r)
        {
            [$info, $branches, $open, $closed] = array_slice($answers, 4 * $i, 4);
            $row = ['repo' => $r['repo'], 'name' => $r['name'], 'default' => '', 'autoDelete' => null, 'branches' => [], 'other' => 0, 'error' => ''];
            if ($info['body'] === null || $branches['body'] === null)
            {
                $row['error'] = $info['error'] ?: $branches['error'] ?: 'GitHub didn\'t answer.';
                $out['repos'][] = $row;
                continue;
            }
            $row['default'] = (string)($info['body']['default_branch'] ?? 'main');
            $row['autoDelete'] = isset($info['body']['delete_branch_on_merge']) ? (bool)$info['body']['delete_branch_on_merge'] : null;
            $openHeads = [];
            foreach ((array)($open['body'] ?? []) as $pr)
                if (is_array($pr) && isset($pr['head']['ref']))
                    $openHeads[(string)$pr['head']['ref']] = true;
            $closedBy = [];   // head ref => the newest closed pull request from it
            foreach ((array)($closed['body'] ?? []) as $pr)
                if (is_array($pr) && isset($pr['head']['ref'], $pr['number']) && !isset($closedBy[(string)$pr['head']['ref']]))
                    $closedBy[(string)$pr['head']['ref']] = $pr;
            $compared = 0;
            foreach ((array)$branches['body'] as $b)
            {
                if (!is_array($b) || !isset($b['name']) || !self::ValidRef((string)$b['name']))
                    continue;
                $name = (string)$b['name'];
                if ($name === $row['default'] || !empty($b['protected']) || isset($openHeads[$name]))
                    continue;
                $item = ['repo' => $r['repo'], 'name' => $name, 'sha' => (string)($b['commit']['sha'] ?? ''), 'reason' => '', 'when' => '', 'pull' => null,
                    'checkedOut' => ($checkedOut[strtolower($r['repo'])] ?? '') === $name, 'ahead' => 0];
                if (isset($closedBy[$name]))
                {
                    $pr = $closedBy[$name];
                    $merged = !empty($pr['merged_at']);
                    $item['reason'] = $merged ? 'merged' : 'closed';
                    $item['when'] = (string)($merged ? $pr['merged_at'] : ($pr['closed_at'] ?? ''));
                    $item['pull'] = ['number' => (int)$pr['number'], 'title' => (string)($pr['title'] ?? ''), 'url' => (string)($pr['html_url'] ?? '')];
                    $row['branches'][] = $item;
                }
                elseif ($compared < self::COMPARES_PER_REPO)
                {
                    $compared++;
                    $compares[] = [$i, $item, "repos/{$r['repo']}/compare/" . rawurlencode($row['default']) . '...' . str_replace('%2F', '/', rawurlencode($name))];
                }
                else
                    $row['other']++;
            }
            $out['repos'][] = $row;
        }
        // Branches with no pull request: the ones the default branch already contains can go; the rest have work of their own.
        if ($compares)
        {
            $answers = $this->Fetch(array_column($compares, 2));
            foreach ($compares as $k => [$i, $item])
            {
                $c = $answers[$k]['body'];
                $index = null;
                foreach ($out['repos'] as $n => $row)
                    if ($row['repo'] === $repos[$i]['repo'])
                        $index = $n;
                if ($index === null)
                    continue;
                if ($c === null || !in_array($c['status'] ?? '', ['behind', 'identical', 'ahead', 'diverged'], true))
                {
                    $out['repos'][$index]['other']++;
                    continue;
                }
                if ((int)($c['ahead_by'] ?? 0) > 0)
                {
                    $out['repos'][$index]['other']++;
                    continue;
                }
                $item['reason'] = 'behind';
                $item['when'] = (string)($c['merge_base_commit']['commit']['committer']['date'] ?? '');
                $out['repos'][$index]['branches'][] = $item;
            }
        }
        foreach ($out['repos'] as &$row)
        {
            usort($row['branches'], fn($a, $b) => strcmp($b['when'], $a['when']));
            $out['total'] += count($row['branches']);
        }
        unset($row);
        $out['rate'] = $this->rate['remaining'] === null ? null : $this->rate;
        return $out;
    }

    /**
     * Deletes branches (`{repo, name}` each) on GitHub, never a repository's default branch and never one with an open
     * pull request. Every item gets an answer: what went, and what didn't with why.
     * @return array{deleted: list<array{repo: string, name: string}>, failed: list<array{repo: string, name: string, error: string}>}
     */
    public function DeleteBranches(array $items): array
    {
        $want = [];
        foreach ($items as $it)
        {
            $repo = (string)($it['repo'] ?? '');
            $name = (string)($it['name'] ?? '');
            if (!self::ValidRepo($repo) || !self::ValidRef($name))
                throw new \InvalidArgumentException('Which branch? (owner/name and the branch\'s name)');
            $want["$repo\0$name"] = ['repo' => $repo, 'name' => $name];
        }
        if (!$want)
            throw new \InvalidArgumentException('Tick the branches to delete.');
        if (count($want) > 200)
            throw new \InvalidArgumentException('That\'s a lot at once: at most 200 branches.');
        $repos = array_values(array_unique(array_column($want, 'repo')));
        $paths = [];
        foreach ($repos as $repo)
        {
            $paths[] = "repos/$repo";
            $paths[] = "repos/$repo/pulls?state=open&per_page=30";
        }
        $answers = $this->Fetch($paths);
        $defaults = [];
        $openHeads = [];
        foreach ($repos as $i => $repo)
        {
            $defaults[$repo] = (string)($answers[2 * $i]['body']['default_branch'] ?? '');
            foreach ((array)($answers[2 * $i + 1]['body'] ?? []) as $pr)
                if (is_array($pr) && isset($pr['head']['ref']))
                    $openHeads[$repo][(string)$pr['head']['ref']] = true;
        }
        $out = ['deleted' => [], 'failed' => []];
        $go = [];
        foreach ($want as $it)
        {
            if ($defaults[$it['repo']] === '')
                $out['failed'][] = $it + ['error' => 'GitHub didn\'t say which branch is the default one, so nothing was deleted there.'];
            elseif ($it['name'] === $defaults[$it['repo']])
                $out['failed'][] = $it + ['error' => 'That is the default branch.'];
            elseif (isset($openHeads[$it['repo']][$it['name']]))
                $out['failed'][] = $it + ['error' => 'It has an open pull request.'];
            else
                $go[] = $it;
        }
        if ($go)
        {
            $results = self::GhMany(array_map(fn($it) => ['api', '-X', 'DELETE', "repos/{$it['repo']}/git/refs/heads/{$it['name']}"], $go), 60);
            foreach ($go as $k => $it)
            {
                if ($results[$k]['code'] === 0)
                    $out['deleted'][] = $it;
                else
                    $out['failed'][] = $it + ['error' => GitHub::Problem($results[$k]['out'])];
            }
        }
        return $out;
    }

    /**
     * Switches GitHub's "automatically delete head branches" on or off for repositories (`[]` = every one watched):
     * the branch of a pull request merged by hand goes with it from then on.
     * @return list<array{repo: string, on: ?bool, error: string}>
     */
    public function SetAutoDelete(array $repos, bool $on): array
    {
        if (!$repos)
            $repos = array_map(fn($r) => $r['repo'], $this->Repos());
        foreach ($repos as $repo)
            if (!is_string($repo) || !self::ValidRepo($repo))
                throw new \InvalidArgumentException('Which repository? (owner/name)');
        $repos = array_values(array_unique($repos));
        $results = self::GhMany(array_map(fn($repo) => ['api', '-X', 'PATCH', "repos/$repo", '-F', 'delete_branch_on_merge=' . ($on ? 'true' : 'false'), '--jq', '.delete_branch_on_merge'], $repos), 60);
        $out = [];
        foreach ($repos as $i => $repo)
        {
            $r = $results[$i];
            $out[] = $r['code'] === 0
                ? ['repo' => $repo, 'on' => trim($r['out']) === 'true', 'error' => '']
                : ['repo' => $repo, 'on' => null, 'error' => GitHub::Problem($r['out'])];
            // The repository's cached answer is stale now.
            @unlink($this->CacheFile("repos/$repo"));
        }
        return $out;
    }

    // endregion
}
