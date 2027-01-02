<?php

namespace XeDeveloper;

/**
 * Longer work (composer, building an app, running one, downloading phpxe-desktop) as background jobs: a JSON spec
 * in <data>/jobs, run by bin/job.php on its own (`Proc::Detach`: its own session on Linux, started by the launcher on
 * Windows), so it outlives the request that started it and can be stopped as a whole (its process group; the process
 * tree on Windows). The page follows <id>.log; <id>.exit holds how it ended.
 *
 * A job is a list of steps (argument lists, never shell strings); the first that fails ends it.
 */
final class Jobs
{
    public const KEEP = 60;

    public function __construct(private string $dir)
    {
        @mkdir($dir, 0775, true);
    }

    /**
     * @param list<array{label: string, argv?: list<string>, cwd?: ?string, write?: array{path: string, content: string}}> $steps
     * @param array $meta anything to keep with it: kind, project, then (what to do once it worked)
     */
    public function Start(string $title, array $steps, array $meta = [], array $env = []): string
    {
        if ($steps === [])
            throw new \InvalidArgumentException('Nothing to run.');
        foreach ($steps as $s)
            if ((!is_array($s['argv'] ?? null) || $s['argv'] === []) && !isset($s['write']['path'], $s['write']['content']))
                throw new \InvalidArgumentException('A step without a command.');
        $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $env = Proc::Env($env);
        // bin/job.php starts each step as it is written here: on Windows `composer` and vendor/bin/<name> are named as their files first.
        foreach ($steps as &$s)
            if (is_array($s['argv'] ?? null))
                $s['argv'] = Proc::Startable($s['argv'], $env['PATH'] ?? $env['Path'] ?? '', $s['cwd'] ?? null);
        unset($s);
        $spec = $meta + ['id' => $id, 'title' => $title, 'steps' => $steps, 'env' => $env, 'started' => time()];
        $spec['id'] = $id;
        file_put_contents("$this->dir/$id.json", json_encode($spec, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        touch("$this->dir/$id.log");
        $runner = dirname(__DIR__) . '/bin/job.php';
        if (!Proc::Detach(Proc::Script($runner, "$this->dir/$id.json"), null, "$this->dir/$id.log"))
            throw new \RuntimeException('The job couldn\'t start.');
        $this->Prune();
        return $id;
    }

    /** @return array|null the job: spec, state (running|ok|failed|stopped|lost), exit, log from byte $from */
    public function Get(string $id, int $from = 0): ?array
    {
        if (!preg_match('/^[0-9]{8}-[0-9]{6}-[0-9a-f]{6}$/', $id) || !is_file("$this->dir/$id.json"))
            return null;
        $spec = json_decode((string)file_get_contents("$this->dir/$id.json"), true) ?: [];
        unset($spec['env']);
        $exit = is_file("$this->dir/$id.exit") ? json_decode((string)file_get_contents("$this->dir/$id.exit"), true) : null;
        $pid = (int)@file_get_contents("$this->dir/$id.pid");
        if ($exit !== null)
            $state = $exit['state'] ?? (($exit['code'] ?? 1) === 0 ? 'ok' : 'failed');
        elseif ($pid > 0 && !self::Alive($pid) || $pid === 0 && time() - (int)($spec['started'] ?? 0) > 20)
            $state = 'lost';
        else
            $state = 'running';
        $log = '';
        $size = (int)@filesize("$this->dir/$id.log");
        if ($from < $size)
        {
            $f = fopen("$this->dir/$id.log", 'r');
            fseek($f, $from);
            $log = (string)fread($f, min(1 << 20, $size - $from));
            fclose($f);
        }
        return $spec + ['state' => $state, 'exit' => $exit, 'log' => Proc::Plain($log), 'next' => $from + strlen($log)];
    }

    /** @return list<array> the newest first; with $project, only that project's */
    public function List(?string $project = null, int $limit = 20): array
    {
        $out = [];
        $files = glob("$this->dir/*.json") ?: [];
        rsort($files);
        foreach ($files as $f)
        {
            $job = $this->Get(basename($f, '.json'), PHP_INT_MAX);
            if ($job === null || $project !== null && ($job['project'] ?? null) !== $project)
                continue;
            unset($job['log'], $job['steps']);
            $out[] = $job;
            if (count($out) >= $limit)
                break;
        }
        return $out;
    }

    /** The running job of this kind for this project, if any (one "run" per app at a time). */
    public function Running(string $kind, ?string $project = null): ?array
    {
        foreach ($this->List($project, self::KEEP) as $job)
            if (($job['kind'] ?? '') === $kind && $job['state'] === 'running')
                return $job;
        return null;
    }

    public function Stop(string $id): bool
    {
        $job = $this->Get($id, PHP_INT_MAX);
        if ($job === null || $job['state'] !== 'running')
            return false;
        $pid = (int)@file_get_contents("$this->dir/$id.pid");
        if ($pid > 1)
        {
            // The whole group: the runner and everything it started (setsid made it the group's leader).
            self::Kill($pid, 'TERM');
            for ($i = 0; $i < 30 && self::Alive($pid); $i++)
                usleep(100000);
            if (self::Alive($pid))
                self::Kill($pid, 'KILL');
        }
        if (!is_file("$this->dir/$id.exit"))
            file_put_contents("$this->dir/$id.exit", json_encode(['state' => 'stopped', 'code' => null, 'at' => time()]));
        file_put_contents("$this->dir/$id.log", "\n■ Stopped.\n", FILE_APPEND);
        return true;
    }

    public static function Alive(int $pid): bool
    {
        if (\Phpxe\Desktop\Places::IsWindows())
        {
            // tasklist prints a CSV row for the process, or a line saying nothing matched.
            $r = Proc::Run(['tasklist', '/FI', "PID eq $pid", '/NH', '/FO', 'CSV'], null, 10);
            return str_contains($r['out'], "\"$pid\"");
        }
        if (!is_dir("/proc/$pid"))
            return false;
        $stat = (string)@file_get_contents("/proc/$pid/stat");
        // A zombie (Z) has finished.
        return !preg_match('/^\d+ \(.*\) Z/s', $stat);
    }

    /**
     * Ends a process with everything it started: on Linux the signal to its process group (it leads one: Detach), on
     * Windows taskkill of its tree (which knows no signals: TERM and KILL both end it at once).
     */
    public static function Kill(int $pid, string $signal): void
    {
        if (\Phpxe\Desktop\Places::IsWindows())
            Proc::Run(['taskkill', '/PID', (string)$pid, '/T', '/F'], null, 10);
        else
            Proc::Run(['kill', "-$signal", '--', "-$pid"], null, 5);
    }

    private function Prune(): void
    {
        $files = glob("$this->dir/*.json") ?: [];
        rsort($files);
        foreach (array_slice($files, self::KEEP) as $f)
        {
            $id = basename($f, '.json');
            if ($this->Get($id, PHP_INT_MAX)['state'] === 'running')
                continue;
            foreach (['json', 'log', 'exit', 'pid'] as $ext)
                @unlink("$this->dir/$id.$ext");
        }
    }
}
