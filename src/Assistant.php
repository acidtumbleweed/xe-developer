<?php

namespace XeDeveloper;

use XeAgent\Client\XeAgent;
use XeAgent\Client\XeAgentError;

// xe-agent's client, copied from xe-agent (one file, two classes): loaded here, so it never depends on the autoloader.
require_once __DIR__ . '/../lib/XeAgent.php';

/**
 * The assistant, through xe-agent (the person's own local AI gateway: their agents, budgets and approvals). It sees your
 * apps and the one you're in, looks things up by itself (`READS`: files, search, Git, components, a check, phpxe's
 * docs), and answers with commands the page carries out at once (`COMMANDS`: run, build, stop, check, open, fetch) and
 * changes you apply (`CHANGES`: files, a new app, Git). Every action is checked here (`Clean`); the page then uses the
 * same endpoints as its own buttons, which check again. `Command()` understands short typed commands ("run", "build
 * notes", "pull") without asking the AI at all.
 */
final class Assistant
{
    public const APP = 'com.acidtumbleweed.xedeveloper';
    public const TASK = 'dev-assistant';
    public const TASKS = [
        ['name' => self::TASK, 'label' => 'Help build apps', 'effort' => 'high', 'needs' => ['schema'],
         'description' => 'Reads your apps\' files, writes components and code you apply, starts new apps, runs and builds them, and does Git for you.'],
    ];
    public const READS = ['list_files', 'read_file', 'search_code', 'git_status', 'git_diff', 'git_log', 'list_components', 'check', 'docs', 'github_activity'];
    public const COMMANDS = ['run_app', 'serve_app', 'build_app', 'stop_app', 'check_app', 'open', 'fetch'];
    public const CHANGES = ['write_file', 'delete_file', 'new_project', 'git_commit', 'git_pull', 'git_push', 'git_branch', 'install_packages', 'add_package', 'clone_repo'];
    /** The libraries in knowledge/ (bin/knowledge.php), and `app` = the app's own README.md / CLAUDE.md. */
    public const DOCS = ['phpxe', 'phpxe-desktop', 'app'];
    public const KNOWLEDGE = __DIR__ . '/../knowledge';
    public const MAX_STEPS = 6;
    public const MAX_PROMPT = 4000;
    public const MAX_ACTIONS = 24;
    public const MAX_READ = 60000;
    public const MAX_WRITE = 1000000;
    public const MAX_LISTED = 400;

    private ?object $agent = null;
    private bool $tried = false;

    /** $connect() returns the connection (an XeAgent, or anything with Ask/Status/Check) or null when xe-agent isn't running. */
    public function __construct(private \Closure $connect, private Store $store, private ?Jobs $jobs = null, private ?Activity $activity = null)
    {
    }

    public static function ForApp(string $dataDir, Store $store, Jobs $jobs): self
    {
        return new self(fn() => XeAgent::Connect(self::APP, 'xe-developer', self::TASKS, $dataDir . '/xe-agent.key',
            'Helps you build phpxe-desktop apps: components, code, new apps, running, building and Git.'), $store, $jobs, new Activity($store, "$dataDir/cache"));
    }

    private function Agent(): ?object
    {
        if (!$this->tried)
        {
            $this->tried = true;
            try
            {
                $this->agent = ($this->connect)();
            }
            catch (XeAgentError)
            {
                $this->agent = null;
            }
        }
        return $this->agent;
    }

    /** For the page: running (xe-agent answers), status (allowed | pending | blocked), message (what to do when it can't be used). */
    public function State(): array
    {
        $a = $this->Agent();
        if ($a === null)
            return ['running' => false, 'status' => '', 'message' => 'Asking the AI needs xe-agent: install it from xe-market, start it and add an agent. Typed commands (run, build, stop, pull…) work without it.'];
        $status = $a->Status();
        if ($status === 'allowed')
        {
            try
            {
                $status = (string)($a->Check()['status'] ?? $status);
            }
            catch (XeAgentError)
            {
            }
        }
        return ['running' => true, 'status' => $status, 'message' => match ($status) {
            'allowed' => '',
            'pending' => 'Allow xe-developer in xe-agent first (it\'s waiting in its window).',
            default => 'xe-developer is blocked in xe-agent.',
        }];
    }

    // region typed commands

    /**
     * A short typed command, understood here without the AI: run/start/launch [app], build [app], stop [app], check
     * [app], open <app or file>, fetch/pull/push [app], commit <message>, install [app], new branch <name>. Null when
     * it isn't one (then it's a question for the AI).
     * @return array{commands: list<array>, proposals: list<array>}|null
     */
    public function Command(string $text, ?string $current): ?array
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');
        $text = rtrim($text, '.!');
        if ($text === '' || mb_strlen($text) > 120)
            return null;
        $rest = fn(string $s) => trim(preg_replace('/^(the|my)\s+/i', '', trim(preg_replace('/\s+(app|project)$/i', '', trim($s)) ?? '')) ?? '');
        $one = function (array $raw) use ($current): ?array {
            $a = $this->Clean($raw, $current);
            if ($a === null)
                return null;
            return in_array($a['type'], self::CHANGES, true) ? ['commands' => [], 'proposals' => [$a]] : ['commands' => [$a], 'proposals' => []];
        };
        if (preg_match('/^(?:run|start|launch)(?:\s+(.*))?$/i', $text, $m))
            return $one(['type' => 'run_app', 'project' => $rest($m[1] ?? '')]);
        if (preg_match('/^serve(?:\s+(.*))?$/i', $text, $m))
            return $one(['type' => 'serve_app', 'project' => $rest($m[1] ?? '')]);
        if (preg_match('/^build(?:\s+(.*))?$/i', $text, $m))
            return $one(['type' => 'build_app', 'project' => $rest($m[1] ?? '')]);
        if (preg_match('/^(?:stop|quit|close)(?:\s+(.*))?$/i', $text, $m))
            return $one(['type' => 'stop_app', 'project' => $rest($m[1] ?? '')]);
        if (preg_match('/^check(?:\s+(.*))?$/i', $text, $m))
            return $one(['type' => 'check_app', 'project' => $rest($m[1] ?? '')]);
        if (preg_match('/^(fetch|pull|push)(?:\s+(.*))?$/i', $text, $m))
            return $one(['type' => strtolower($m[1]) === 'fetch' ? 'fetch' : 'git_' . strtolower($m[1]), 'project' => $rest($m[2] ?? '')]);
        if (preg_match('/^install(?:\s+packages)?(?:\s+(?:for|in)\s+(.*))?$/i', $text, $m))
            return $one(['type' => 'install_packages', 'project' => $rest($m[1] ?? '')]);
        if (preg_match('/^commit\s+(.+)$/i', $text, $m))
            return $one(['type' => 'git_commit', 'message' => trim($m[1], " \"'")]);
        if (preg_match('/^(?:new\s+branch|branch)\s+(\S+)$/i', $text, $m))
            return $one(['type' => 'git_branch', 'name' => $m[1]]);
        if (preg_match('/^(?:open|go\s+to|show|edit)\s+(.+)$/i', $text, $m))
        {
            $what = $rest($m[1]);
            if ($this->Project($what, null) !== null)
                return $one(['type' => 'open', 'project' => $what]);
            $file = $current !== null ? $this->FindFile($current, $what) : null;
            return $file === null ? null : $one(['type' => 'open', 'path' => $file]);
        }
        return null;
    }

    /** A file in the app by its path, or by its name when only one file has it ("index.html", "layout"). */
    private function FindFile(string $root, string $what): ?string
    {
        $what = trim($what, '/ ');
        if ($what === '')
            return null;
        if (($full = Projects::Resolve($root, $what)) !== null && is_file($full))
            return $what;
        $found = [];
        foreach ($this->Paths($root) as $p)
        {
            $base = basename($p);
            if (strcasecmp($base, $what) === 0 || strcasecmp(pathinfo($base, PATHINFO_FILENAME), $what) === 0)
                $found[] = $p;
        }
        return count($found) === 1 ? $found[0] : null;
    }

    // endregion

    // region asking the AI

    /**
     * One request: the agent may look things up (up to `MAX_STEPS` rounds) before it answers. $history = earlier turns
     * [['ask' => …, 'reply' => …], …]; $current = the app the person is in (a path in the list) and $file the file open
     * in the editor.
     * @return array reply, commands, proposals (cleaned actions, each with `summary`), looked, effort, agent, cost_usd
     */
    public function Ask(string $prompt, array $history = [], ?string $current = null, ?string $file = null, string $page = ''): array
    {
        $prompt = mb_substr(trim($prompt), 0, self::MAX_PROMPT);
        if ($prompt === '')
            throw new AiError('Say what you\'d like.', 422);
        $current = $this->Current($current);
        $a = $this->Agent() ?? throw new AiError('Asking the AI needs xe-agent: install it from xe-market and start it. Typed commands (run, build, stop, pull…) work without it.', 503);
        $messages = [];
        foreach (array_slice($history, -6) as $turn)
        {
            $ask = mb_substr(trim((string)($turn['ask'] ?? '')), 0, self::MAX_PROMPT);
            $reply = mb_substr(trim((string)($turn['reply'] ?? '')), 0, self::MAX_PROMPT);
            if ($ask !== '' && $reply !== '')
                array_push($messages, ['role' => 'user', 'content' => $ask], ['role' => 'assistant', 'content' => $reply]);
        }
        $messages[] = ['role' => 'user', 'content' => "xe-developer now:\n" . json_encode($this->Context($current, $file, $page), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            . "\n\nWhat the person asks: $prompt"];
        $commands = $proposals = $looked = [];
        $cost = 0.0;
        $r = [];
        for ($step = 1; $step <= self::MAX_STEPS; $step++)
        {
            try
            {
                $r = $a->Ask(self::TASK, $messages, [
                    'system' => self::System(),
                    'schema' => self::Schema(),
                    'max_tokens' => 32000,
                    // The same long instructions (the foundation and both READMEs) on every step and every question.
                    'cache' => true,
                    'summary' => $step === 1 ? "Developer: $prompt" : "Developer (step $step): $prompt",
                ]);
            }
            catch (XeAgentError $e)
            {
                throw AiError::From($e);
            }
            $cost += (float)($r['cost_usd'] ?? 0);
            if (($r['stop'] ?? '') === 'refusal')
                throw new AiError('The agent wouldn\'t do that.', 422);
            if (!is_array($r['data'] ?? null))
                throw new AiError(($r['stop'] ?? '') === 'max_tokens' ? 'The answer was cut short: ask for less at once, or try a higher effort in xe-agent.' : 'The agent\'s answer wasn\'t in the expected form.', 502);
            $reads = [];
            foreach (array_slice((array)($r['data']['actions'] ?? []), 0, self::MAX_ACTIONS) as $raw)
            {
                $act = $this->Clean(is_array($raw) ? $raw : [], $current);
                if ($act === null)
                    continue;
                if (in_array($act['type'], self::READS, true))
                    $reads[] = $act;
                elseif (in_array($act['type'], self::COMMANDS, true))
                    $commands[] = $act;
                else
                    $proposals[] = $act;
            }
            if (!$reads || $step === self::MAX_STEPS)
                break;
            $results = [];
            foreach (array_slice($reads, 0, 8) as $act)
            {
                $looked[] = $act['summary'];
                $results[] = ['looked' => $act['summary'], 'found' => $this->Read($act)];
            }
            $messages[] = ['role' => 'assistant', 'content' => json_encode($r['data'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
            $messages[] = ['role' => 'user', 'content' => "What you looked up:\n" . json_encode($results, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                . ($step === self::MAX_STEPS - 1 ? "\n\nNow answer: no more look-ups." : '')];
        }
        return [
            'reply' => mb_substr(trim((string)($r['data']['reply'] ?? '')), 0, 8000),
            'commands' => $this->Unique($commands),
            'proposals' => $this->Unique($proposals),
            'looked' => $looked,
            'effort' => (string)($r['effort'] ?? ''),
            'agent' => (string)($r['agent'] ?? ''),
            'cost_usd' => round($cost, 4),
        ];
    }

    /** The last of each action wins (a file written twice = the later content), in first-seen order. */
    private function Unique(array $acts): array
    {
        $out = [];
        foreach ($acts as $a)
        {
            $key = $a['type'] . "\0" . ($a['project'] ?? '') . "\0" . ($a['path'] ?? '') . "\0" . ($a['folder'] ?? '') . "\0" . ($a['name'] ?? '');
            $out[$key] = $a;
        }
        return array_values($out);
    }

    /** The current app's path when it's one of yours, else null. */
    private function Current(?string $p): ?string
    {
        $p = $p === null ? '' : rtrim($p, '/');
        return $p !== '' && in_array($p, $this->store->Projects(), true) && is_dir($p) ? $p : null;
    }

    /** What the agent sees: your apps, the one you're in (files, components, Git), the file open in the editor. */
    public function Context(?string $current, ?string $file, string $page = ''): array
    {
        $apps = [];
        foreach ($this->store->Projects() as $p)
        {
            $info = Projects::Inspect($p);
            $apps[] = array_filter(['name' => $info['name'] ?? basename($p), 'folder' => $p, 'kind' => $info === null ? 'missing'
                : (!empty($info['source']) ? 'source' : (!empty($info['console']) ? 'console' : $info['kind']))], fn($v) => $v !== '');
        }
        $templates = [];
        foreach (Projects::TEMPLATES as $key => $t)
            $templates[$key] = $t['about'];
        $out = ['page' => $page, 'apps' => $apps, 'templates' => $templates, 'new_app_folder' => $this->NewParent()];
        $project = $current !== null ? Projects::Inspect($current) : null;
        if ($project !== null)
        {
            $git = Git::Available() ? Git::Status($current) : ['repo' => false];
            $paths = $this->Paths($current);
            $out['current_app'] = array_filter([
                'name' => $project['name'],
                'folder' => $current,
                'id' => $project['id'],
                'version' => $project['version'],
                'kind' => !empty($project['source']) ? 'source' : ($project['console'] ? 'console' : $project['kind']),
                'packages_installed' => $project['installed'],
                'problem' => $project['problem'] ?: null,
                'running' => $this->jobs?->Running('run', $current) !== null,
                'web_side' => ($project['web'] ?? null) !== null ? ($project['web']['problem'] ?? 'yes: serve_app starts PHP\'s server on it (phpxe-web.json)') : null,
                'serving' => $this->jobs?->Running('serve', $current) !== null,
                'components' => array_slice(array_map(fn($c) => $c['name'] . ' = ' . $c['path'], Projects::Components($current)), 0, 150),
                'files' => array_slice($paths, 0, 300),
                'more_files' => count($paths) > 300 ? count($paths) - 300 : null,
                'git' => $git['repo'] ? array_filter(['branch' => $git['branch'], 'upstream' => $git['upstream'], 'ahead' => $git['ahead'] ?: null,
                    'behind' => $git['behind'] ?: null, 'changed' => array_slice(array_map(fn($f) => $f['label'] . ': ' . $f['path'], $git['files']), 0, 60)], fn($v) => $v !== null && $v !== [])
                    : 'not a Git repository',
            ], fn($v) => $v !== null && $v !== []);
            if ($file !== null && $file !== '')
            {
                try
                {
                    $f = Projects::Read($current, $file);
                    $out['open_file'] = ['path' => $f['path'], 'content' => self::Cut($f['content'], 30000)];
                }
                catch (\InvalidArgumentException)
                {
                }
            }
        }
        return $out;
    }

    private function NewParent(): string
    {
        return (string)($this->store->Get('new_parent') ?: rtrim((string)getenv('HOME'), '/') . '/Projects');
    }

    /** Every file's path in an app (the editor's tree, flat). */
    private function Paths(string $root): array
    {
        $out = [];
        $walk = function (array $nodes) use (&$walk, &$out) {
            foreach ($nodes as $n)
                $n['dir'] ? $walk($n['children']) : $out[] = $n['path'];
        };
        $walk(Projects::Tree($root));
        return $out;
    }

    private static function Cut(string $s, int $max): string
    {
        return strlen($s) <= $max ? $s : mb_strcut($s, 0, $max) . "\n… (cut: " . strlen($s) . ' bytes in all)';
    }

    // endregion

    // region actions

    /**
     * One of your apps by what the agent or the person called it: "" = the current one; else its folder, its name or
     * its folder's name (any case).
     */
    public function Project(string $ref, ?string $current): ?array
    {
        $ref = trim($ref);
        $list = array_values(array_filter($this->store->Projects(), 'is_dir'));
        $path = null;
        if ($ref === '')
            $path = $current;
        elseif (in_array(rtrim($ref, '/'), $list, true))
            $path = rtrim($ref, '/');
        else
        {
            $want = Projects::Slug($ref);
            foreach ([fn($p) => strcasecmp(Projects::Inspect($p)['name'] ?? '', $ref) === 0, fn($p) => strcasecmp(basename($p), $ref) === 0,
                fn($p) => Projects::Slug(Projects::Inspect($p)['name'] ?? basename($p)) === $want || Projects::Slug(basename($p)) === $want] as $test)
            {
                $hits = array_values(array_filter($list, $test));
                if (count($hits) === 1)
                {
                    $path = $hits[0];
                    break;
                }
            }
        }
        return $path === null ? null : Projects::Inspect($path);
    }

    /**
     * An action from the agent (or a typed command) checked and normalised, with `project` = the app's folder,
     * `app` = its name and a `summary` for the person; null when it can't be done.
     */
    public function Clean(array $a, ?string $current = null): ?array
    {
        $type = (string)($a['type'] ?? '');
        $str = fn($k, $max = 300) => mb_substr(trim((string)($a[$k] ?? '')), 0, $max);
        $out = ['type' => $type, 'reason' => $str('reason', 400)];
        if ($type === 'new_project')
            return $this->CleanNew($a, $out);
        if ($type === 'github_activity')
            return $out + ['summary' => 'What\'s happening on GitHub (runs and pull requests)'];
        if ($type === 'docs')
        {
            $name = in_array($str('name', 40), self::DOCS, true) ? $str('name', 40) : 'phpxe';
            $q = $str('query', 120);
            $chapter = preg_match('/^[a-z0-9\-]+$/', $str('path', 80)) ? $str('path', 80) : '';
            if ($name === 'app')
            {
                $project = $this->Project($str('project', 500), $current);
                if ($project === null)
                    return null;
                return $out + ['name' => 'app', 'project' => $project['path'], 'app' => $project['name'], 'query' => $q, 'chapter' => '',
                    'summary' => "{$project['name']}'s own notes" . ($q !== '' ? " on “{$q}”" : '')];
            }
            return $out + ['name' => $name, 'query' => $q, 'chapter' => $chapter,
                'summary' => $chapter !== '' ? "The $name guide: $chapter" : "The $name guide" . ($q !== '' ? " on “{$q}”" : ': its chapters')];
        }
        if (!in_array($type, [...self::READS, ...self::COMMANDS, ...self::CHANGES], true))
            return null;
        $project = $this->Project($str('project', 500), $current);
        if ($project === null)
            return null;
        $root = $project['path'];
        $name = $project['name'];
        $out += ['project' => $root, 'app' => $name];
        $path = trim(str_replace('\\', '/', $str('path', 500)), '/');
        $file = function () use ($root, $path): ?string {
            $full = $path !== '' ? Projects::Resolve($root, $path) : null;
            return $full !== null && is_file($full) ? $full : null;
        };
        $repo = fn() => Git::Available() && Git::IsRepo($root);
        $isApp = empty($project['source']);
        switch ($type)
        {
            case 'list_files':
                return $out + ['path' => $path, 'summary' => "Files in $name" . ($path !== '' ? "/$path" : '')];
            case 'read_file':
                return $file() === null ? null : $out + ['path' => $path, 'summary' => "Read $path ($name)"];
            case 'search_code':
                $q = $str('query', 120);
                return $q === '' ? null : $out + ['query' => $q, 'summary' => "Search $name for “{$q}”"];
            case 'git_status':
            case 'git_log':
                return $repo() ? $out + ['summary' => ($type === 'git_status' ? 'Git changes in ' : 'Recent commits in ') . $name] : null;
            case 'git_diff':
                return $repo() ? $out + ['path' => $path, 'summary' => 'What changed in ' . ($path !== '' ? $path : $name)] : null;
            case 'list_components':
                return $out + ['summary' => "Components in $name"];
            case 'check':
                return $isApp ? $out + ['summary' => "Check $name compiles"] : null;
            case 'run_app':
                return $isApp ? $out + ['console' => (bool)$project['console'], 'summary' => "Run $name"] : null;
            case 'serve_app':
                // A site's Serve is its Run; an app with a web side (phpxe-web.json) has a Serve of its own.
                if (!empty($project['site']))
                    return ['type' => 'run_app', 'reason' => $out['reason'], 'project' => $root, 'app' => $name, 'console' => false, 'summary' => "Serve $name"];
                return $isApp && ($project['web'] ?? null) !== null ? $out + ['summary' => "Serve $name on the web"] : null;
            case 'build_app':
                return $isApp ? $out + ['summary' => "Build $name"] : null;
            case 'stop_app':
                $job = $this->jobs?->Running('run', $root);
                $serve = $this->jobs?->Running('serve', $root);
                return $out + ['job' => $job['id'] ?? '', 'serve' => $serve['id'] ?? '', 'summary' => "Stop $name"];
            case 'check_app':
                return $isApp ? $out + ['summary' => "Check $name"] : null;
            case 'open':
                if ($path !== '' && $file() === null)
                    return null;
                return $out + ['path' => $path, 'summary' => $path !== '' ? "Open $path" : "Open $name"];
            case 'fetch':
            case 'git_pull':
            case 'git_push':
                if (!$repo())
                    return null;
                return $out + ['summary' => match ($type) { 'fetch' => 'Fetch', 'git_pull' => 'Pull', default => 'Push' } . " $name"];
            case 'git_branch':
                $branch = $str('name', 100);
                if (!$repo() || !preg_match('#^[\w][\w.\-/]*$#', $branch) || str_contains($branch, '..') || str_ends_with($branch, '.lock'))
                    return null;
                return $out + ['name' => $branch, 'summary' => "New branch $branch in $name"];
            case 'git_commit':
                $message = mb_substr(trim((string)($a['message'] ?? '')), 0, 2000);
                if (!$repo() || $message === '')
                    return null;
                $files = [];
                foreach ((array)($a['files'] ?? []) as $f)
                    if (is_string($f) && ($f = trim(str_replace('\\', '/', $f), '/')) !== '' && !str_contains($f, '..'))
                        $files[] = $f;
                $first = strtok($message, "\n");
                return $out + ['message' => $message, 'files' => array_values(array_unique($files)),
                    'summary' => "Commit in $name: “{$first}”" . ($files ? ' (' . count($files) . ' file' . (count($files) === 1 ? '' : 's') . ')' : ' (every change)')];
            case 'install_packages':
                if (Projects::IsPrepared($root))
                    return $out + ['summary' => "Prepare $name's app folder (" . Projects::PREPARE . ': makes ' . Projects::PREPARED . '/ and installs its packages)'];
                return is_file("$root/composer.json") ? $out + ['summary' => "Install $name's packages (composer install)"] : null;
            case 'add_package':
                try
                {
                    [$pkg, $constraint] = Projects::PackageArg($str('name', 120));
                }
                catch (\InvalidArgumentException)
                {
                    return null;
                }
                if (!is_file(($project['app'] ?? $root) . '/composer.json'))
                    return null;
                $dev = $str('query', 10) === 'dev';
                $spec = $constraint !== '' ? "$pkg:$constraint" : $pkg;
                return $out + ['name' => $spec, 'dev' => $dev,
                    'summary' => "Add the Composer package $spec to $name" . ($dev ? ' (for development only)' : '') . " (composer require)"];
            case 'clone_repo':
                $ref = $str('query', 100);
                try
                {
                    $url = Projects::RepoUrl($str('name', 300));
                    Projects::CloneIntoSteps($root, $url, $path, $ref);
                }
                catch (\InvalidArgumentException)
                {
                    return null;
                }
                return $out + ['name' => $url, 'path' => $path, 'ref' => $ref,
                    'summary' => "Clone $url into $name/$path" . ($ref !== '' ? " ($ref)" : '')];
            case 'write_file':
                $full = $path !== '' ? Projects::Resolve($root, $path) : null;
                $content = (string)($a['content'] ?? '');
                if ($full === null || is_dir($full) || !Projects::IsText(basename($full)) || strlen($content) > self::MAX_WRITE || !mb_check_encoding($content, 'UTF-8'))
                    return null;
                $exists = is_file($full);
                $old = $exists && filesize($full) <= self::MAX_WRITE ? (string)file_get_contents($full) : null;
                if ($old === $content)
                    return null;
                return $out + ['path' => $path, 'content' => $content, 'exists' => $exists, 'old' => $old,
                    'summary' => ($exists ? 'Change ' : 'Create ') . $path . ($current === $root ? '' : " in $name")];
            case 'delete_file':
                if ($file() === null || in_array($path, ['phpxe-desktop.json', 'composer.json'], true))
                    return null;
                return $out + ['path' => $path, 'summary' => "Delete $path" . ($current === $root ? '' : " in $name")];
        }
        return null;
    }

    private function CleanNew(array $a, array $out): ?array
    {
        $name = mb_substr(trim((string)($a['name'] ?? '')), 0, 80);
        if ($name === '')
            return null;
        $template = (string)($a['template'] ?? '');
        if (!isset(Projects::TEMPLATES[$template]))
            $template = 'hello';
        $slug = Projects::Slug($name);
        $folder = trim(str_replace('\\', '/', (string)($a['folder'] ?? '')));
        $home = rtrim((string)getenv('HOME'), '/');
        if ($folder === '')
            $folder = $this->NewParent() . '/' . $slug;
        elseif (str_starts_with($folder, '~/'))
            $folder = $home . substr($folder, 1);
        elseif (!str_starts_with($folder, '/'))
            $folder = $this->NewParent() . '/' . trim($folder, '/');
        $folder = rtrim($folder, '/');
        if (str_contains($folder, '/../') || str_ends_with($folder, '/..') || str_contains($folder, "\0") || file_exists($folder))
            return null;
        $id = trim((string)($a['app_id'] ?? ''));
        if (!Projects::ValidId($id))
            $id = 'com.example.' . str_replace('-', '', $slug);
        return $out + ['name' => $name, 'template' => $template, 'folder' => $folder, 'app_id' => $id,
            'summary' => 'New app ' . $name . ' (' . Projects::TEMPLATES[$template]['label'] . ') in ' . ($home !== '' && str_starts_with($folder, "$home/") ? '~/' . substr($folder, strlen($home) + 1) : $folder)];
    }

    /** A look-up the agent asked for, run here. */
    public function Read(array $a): array|string
    {
        try
        {
            $root = $a['project'] ?? '';
            switch ($a['type'])
            {
                case 'list_files':
                    $paths = array_values(array_filter($this->Paths($root), fn($p) => $a['path'] === '' || str_starts_with($p, rtrim($a['path'], '/') . '/')));
                    return count($paths) > self::MAX_LISTED ? [...array_slice($paths, 0, self::MAX_LISTED), '… and ' . (count($paths) - self::MAX_LISTED) . ' more'] : $paths;
                case 'read_file':
                    return self::Cut(Projects::Read($root, $a['path'])['content'], self::MAX_READ);
                case 'search_code':
                    return $this->Search($root, $a['query']);
                case 'git_status':
                    $s = Git::Status($root);
                    return array_filter(['branch' => $s['branch'], 'upstream' => $s['upstream'], 'ahead' => $s['ahead'], 'behind' => $s['behind'], 'state' => $s['state'],
                        'files' => array_map(fn($f) => $f['label'] . ': ' . $f['path'], $s['files'])], fn($v) => $v !== null);
                case 'git_diff':
                    if ($a['path'] !== '')
                        return self::Cut(Git::Diff($root, $a['path']), 40000) ?: 'No changes.';
                    $all = '';
                    foreach (Git::Status($root)['files'] as $f)
                        if ($f['state'] !== 'deleted' && strlen($all) < 40000 && Projects::Resolve($root, $f['path']) !== null)
                            $all .= Git::Diff($root, $f['path']);
                    return self::Cut($all, 40000) ?: 'No changes.';
                case 'git_log':
                    return array_map(fn($c) => "{$c['hash']} {$c['date']} {$c['author']}: {$c['subject']}", Git::Log($root, 15));
                case 'list_components':
                    return array_map(fn($c) => $c['name'] . ' = ' . $c['path'], Projects::Components($root));
                case 'check':
                    $c = Projects::Check(Projects::Inspect($root) ?? []);
                    return ['ok' => $c['ok'], 'out' => self::Cut($c['out'], 8000), 'errors' => $c['errors']];
                case 'docs':
                    return $this->Docs($a['name'], $a['query'], $a['chapter'], $root);
                case 'github_activity':
                    return $this->GitHubActivity();
            }
        }
        catch (\InvalidArgumentException | \RuntimeException $e)
        {
            return ['error' => $e->getMessage()];
        }
        return [];
    }

    /** Lines containing $query (any case) in the app's text files: "path:line: text", at most 60. */
    private function Search(string $root, string $query): array
    {
        $out = [];
        foreach ($this->Paths($root) as $p)
        {
            if (!Projects::IsText(basename($p)) || str_ends_with($p, '.lock'))
                continue;
            $full = Projects::Resolve($root, $p);
            if ($full === null || !is_file($full) || filesize($full) > 512000)
                continue;
            foreach (explode("\n", (string)file_get_contents($full)) as $i => $line)
                if (mb_stripos($line, $query) !== false)
                {
                    $out[] = "$p:" . ($i + 1) . ': ' . mb_substr(trim($line), 0, 200);
                    if (count($out) >= 60)
                        return [...$out, '… more not shown: search for something narrower'];
                }
        }
        return $out ?: ['Nothing found.'];
    }

    /**
     * The `docs` look-up. phpxe / phpxe-desktop: a chapter of its guide by slug, else (no query) the chapters, else the
     * sections of the guide and README that have every word of the query, best first. app: the app's README.md and
     * CLAUDE.md (all of them, or the sections with every word).
     */
    public function Docs(string $name, string $query, string $chapter = '', string $root = ''): array|string
    {
        $words = array_values(array_filter(preg_split('/\s+/', mb_strtolower($query)) ?: []));
        if ($name === 'app')
        {
            $texts = [];
            foreach (['README.md', 'CLAUDE.md'] as $f)
                if ($root !== '' && is_file("$root/$f") && filesize("$root/$f") < 400000)
                    $texts[$f] = (string)file_get_contents("$root/$f");
            if (!$texts)
                return 'This app has no README.md or CLAUDE.md.';
            if (!$words)
                return self::Cut(implode("\n\n", array_map(fn($f, $t) => "=== $f ===\n$t", array_keys($texts), $texts)), 40000);
            return self::Sections($texts, $words, 24000) ?: 'Nothing in its README.md or CLAUDE.md mentions all of “' . $query . '”.';
        }
        $index = self::Index()[$name] ?? null;
        if ($index === null)
            return ['error' => 'The library isn\'t there (knowledge/index.json).'];
        if ($chapter !== '')
        {
            $f = self::KNOWLEDGE . "/$name/$chapter.txt";
            return is_file($f) ? self::Cut((string)file_get_contents($f), self::MAX_READ) : ['error' => "There's no chapter $chapter: ask for the list (an empty query)."];
        }
        if (!$words)
            return ['chapters' => array_map(fn($c) => "{$c['slug']}: {$c['title']} ({$c['part']}) — {$c['about']}", $index['chapters']),
                'how' => 'Read one with path = its slug, or search with query.'];
        $texts = ['README' => (string)@file_get_contents(self::KNOWLEDGE . "/$name/README.txt")];
        foreach ($index['chapters'] as $c)
            $texts["chapter {$c['slug']}"] = (string)@file_get_contents(self::KNOWLEDGE . "/$name/{$c['slug']}.txt");
        return self::Sections($texts, $words, 24000) ?: 'No section mentions all of “' . $query . '”: try fewer words, or list the chapters (an empty query).';
    }

    /** The sections ("## …") of these texts that have every word, those with the most mentions first, up to $max bytes. */
    private static function Sections(array $texts, array $words, int $max): string
    {
        $found = [];
        foreach ($texts as $from => $text)
        {
            $title = strtok($text, "\n");
            foreach (preg_split('/^(?=#{2,3} )/m', $text) ?: [] as $section)
            {
                $low = mb_strtolower($section);
                $hits = 0;
                foreach ($words as $w)
                {
                    if (($n = substr_count($low, $w)) === 0)
                        continue 2;
                    $hits += $n;
                }
                $found[] = ['score' => $hits * 1000 / (strlen($section) + 400), 'text' => "=== $from" . (str_starts_with($title, '# ') ? ' (' . substr($title, 2) . ')' : '') . " ===\n" . trim($section)];
            }
        }
        usort($found, fn($a, $b) => $b['score'] <=> $a['score']);
        $out = '';
        foreach ($found as $f)
        {
            if (strlen($out) + strlen($f['text']) > $max && $out !== '')
                break;
            $out .= $f['text'] . "\n\n";
        }
        return self::Cut(trim($out), $max);
    }

    private static ?array $index = null;

    /** knowledge/index.json: each library's chapters (slug, title, part, about) and the commit it was made from. */
    public static function Index(): array
    {
        return self::$index ??= json_decode((string)@file_get_contents(self::KNOWLEDGE . '/index.json'), true) ?: [];
    }

    // endregion

    // region the format

    /** Every field required ("" / [] when unused): optional fields make the format slow to compile. */
    public static function Schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'reply' => ['type' => 'string'],
                'actions' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'type' => ['type' => 'string', 'enum' => [...self::READS, ...self::COMMANDS, ...self::CHANGES]],
                        'project' => ['type' => 'string'],
                        'path' => ['type' => 'string'],
                        'content' => ['type' => 'string'],
                        'query' => ['type' => 'string'],
                        'name' => ['type' => 'string'],
                        'template' => ['type' => 'string', 'enum' => ['', ...array_keys(Projects::TEMPLATES)]],
                        'folder' => ['type' => 'string'],
                        'app_id' => ['type' => 'string'],
                        'message' => ['type' => 'string'],
                        'files' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'reason' => ['type' => 'string'],
                    ],
                    'required' => ['type', 'project', 'path', 'content', 'query', 'name', 'template', 'folder', 'app_id', 'message', 'files', 'reason'],
                    'additionalProperties' => false,
                ]],
            ],
            'required' => ['reply', 'actions'],
            'additionalProperties' => false,
        ];
    }

    private static ?string $system = null;

    /**
     * The instructions: who it is and the actions, then its foundation (knowledge/foundation.txt and both READMEs).
     * The same bytes every time (no dates, apps or paths), so xe-agent's agents can cache them.
     */
    public static function System(): string
    {
        if (self::$system !== null)
            return self::$system;
        $k = self::Index();
        $read = fn(string $f) => trim((string)@file_get_contents(self::KNOWLEDGE . "/$f"));
        return self::$system = self::Rules()
            . "\n\n" . str_repeat('=', 60) . "\nYOUR FOUNDATION\n" . str_repeat('=', 60) . "\n\n" . $read('foundation.txt')
            . "\n\n" . str_repeat('=', 60) . "\nTHE phpxe README" . (($k['phpxe']['commit'] ?? '') !== '' ? " (phpxe {$k['phpxe']['commit']})" : '') . "\n" . str_repeat('=', 60) . "\n\n" . $read('phpxe/README.txt')
            . "\n\n" . str_repeat('=', 60) . "\nTHE phpxe-desktop README" . (($k['phpxe-desktop']['commit'] ?? '') !== '' ? " (phpxe-desktop {$k['phpxe-desktop']['commit']})" : '') . "\n" . str_repeat('=', 60) . "\n\n" . $read('phpxe-desktop/README.txt');
    }

    /** The Activity page's snapshot, cut to what helps an answer: what runs, what waits, how the last runs went. */
    private function GitHubActivity(): array
    {
        if ($this->activity === null)
            return ['error' => 'Not available here.'];
        $s = $this->activity->Snapshot();
        if (!empty($s['error']))
            return ['error' => $s['error']];
        $latest = [];
        foreach ($s['runs'] as $r)
            if (!$r['active'] && !isset($latest[$r['repo'] . '/' . $r['name']]))
                $latest[$r['repo'] . '/' . $r['name']] = "{$r['repo']}: {$r['name']} on {$r['branch']} {$r['state']} ({$r['updated']})";
        return [
            'repositories' => array_map(fn($r) => $r['repo'], $s['repos']),
            'running' => array_map(fn($r) => "{$r['repo']}: {$r['name']} ({$r['title']}) on {$r['branch']}, {$r['state']} since {$r['started']}", $s['running']),
            'pull_requests' => array_map(fn($p) => "{$p['repo']} #{$p['number']} {$p['title']} ({$p['head']} → {$p['base']}, by {$p['author']}, checks: {$p['checks']['state']})", $s['pulls']),
            'latest_runs' => array_values($latest),
            'problems' => array_map(fn($p) => "{$p['repo']}: {$p['error']}", $s['problems']),
        ];
    }

    private static function Rules(): string
    {
        return "You are the assistant in xe-developer, a desktop app for making phpxe-desktop apps. A phpxe-desktop app is a folder "
            . "with phpxe-desktop.json (id, name, version, docroot public, entry public/index.php, php, window, build, dev), PHP "
            . "code, and usually phpxe templates: pages/*.html and components/*.html compiled to build/ by `vendor/bin/phpxe build` "
            . "(the manifest's dev.run). A component components/card.html is used as <card title=\"{x}\">…</card>: its attributes "
            . "are its variables and <children /> is the caller's content. Template syntax: {name} (escaped), {name[key]}, {name?} "
            . "(optional), <if cond=\"{x}\">…<elseif cond=\"{y}\" />…<else />…</if> (not, eq, gt, gte, lt, lte), <foreach "
            . "collection=\"{list}\" as=\"item\">…<else />…</foreach>, class:active=\"{on}\", <slot name> / <children slot>, "
            . "{...rest}. A literal {name} is written \\{name}. <?php is refused in templates: logic goes in PHP. JavaScript is plain "
            . "modules in public/, no build step. Your foundation (how these apps are made, and the phpxe and phpxe-desktop "
            . "READMEs) follows these instructions; for anything they don't settle, look it up in the guides with docs. Never "
            . "guess syntax or APIs.\n\n"
            . "Each message starts with xe-developer's state: the person's apps (name, folder, kind), the app they're in "
            . "(current_app: files, components, Git changes) and the file open in the editor. You answer with `reply` (plain "
            . "sentences to the person: what you found, what you did or propose, and why; short) and `actions`. Every field "
            . "of an action is required: use \"\" or [] for the ones its type doesn't use. `project` names an app by its name or "
            . "folder; \"\" = the current app. Paths are relative to the app's folder.\n\n"
            . "Look-ups run at once and their results come back to you in the next message (then answer again; you get "
            . self::MAX_STEPS . " rounds in all):\n"
            . "- list_files {project, path (a folder, or \"\" for all)}, read_file {project, path}, search_code {project, query}.\n"
            . "- git_status {project}, git_diff {project, path (\"\" = every change)}, git_log {project}.\n"
            . "- list_components {project}; check {project}: compiles its templates now and gives the errors.\n"
            . "- docs {name, query, path, project}: name phpxe or phpxe-desktop = their full guides (35 and 28 chapters) and "
            . "READMEs: path = a chapter's slug reads it whole, else query = the sections with every word, else (both \"\") the "
            . "list of chapters. name app = the app's own README.md and CLAUDE.md (its conventions: read them before changing an "
            . "app that has them).\n"
            . "- github_activity {}: GitHub across every repository of theirs: workflow runs going now, open pull requests with "
            . "their checks, how each workflow's last run went (the Activity page). Use it for questions about CI, builds on "
            . "GitHub, releases in progress or pull requests waiting.\n"
            . "Commands happen as soon as you answer (use them when the person asks for them):\n"
            . "- run_app, build_app, stop_app, check_app {project}; serve_app {project}: for an app that is also a website (it has a "
            . "phpxe-web.json; current_app says web_side) PHP's own server on its web side, shown in a preview window, beside its "
            . "desktop Run (for a site, the same as run_app); fetch {project}; open {project, path}: shows the app's page, or "
            . "the file in the editor.\n"
            . "Changes are proposals the person applies, one by one or all at once:\n"
            . "- write_file {project, path, content}: the WHOLE new content of the file (a new file, or every line of a changed "
            . "one: read it first and keep what you don't mean to change). delete_file {project, path}.\n"
            . "- new_project {name, template, folder (\"\" = next to their other new apps), app_id (reverse-DNS like "
            . "com.example.notes, or \"\")}: templates are listed in the state. You can't write files into it in the same answer: "
            . "say what you'll do next once it exists.\n"
            . "- git_commit {project, message, files ([] = every change)}, git_pull, git_push, git_branch {project, name} (a new "
            . "branch, switched to), install_packages {project} (composer install).\n"
            . "- add_package {project, name (a Composer package: \"vendor/package\", or with a constraint \"vendor/package:^1.2\"), "
            . "query (\"dev\" = for development only, else \"\")}: composer require; only packages that exist on Packagist (or the "
            . "app's own repositories) and fit its PHP. Prefer a package to copying a library's code into the app.\n"
            . "- clone_repo {project, name (an https:// Git address, or owner/repo on GitHub), path (a NEW folder inside the "
            . "app, like lib/parser), query (a branch or tag, or \"\")}: a shallow clone, e.g. to read a library's code or "
            . "use it through a Composer path repository (then write_file composer.json's repositories + add_package).\n\n"
            . "Rules: read files before changing them and never invent paths, components or APIs. Match the app's own style "
            . "(indentation, naming, how its pages and components are laid out). Keep changes to what was asked; say in reply "
            . "what each change does. A good commit message says what changed and why in plain words. Never put passwords, keys "
            . "or tokens in files. When something is unclear, ask in reply with no actions.";
    }

    // endregion
}
