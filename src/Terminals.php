<?php

namespace XeDeveloper;

/**
 * The built-in terminal: each one is your shell in a real pseudo-terminal, kept by bin/term.php (in its own session,
 * so it outlives page loads: leave the page and come back to it). In <data>/terms/<id>:
 *   .json  what it is (cwd, title, project, size)     .out  everything it printed (trimmed to the last TAIL when big)
 *   .in    what you typed (bin/term.php feeds it to the shell)      .pid / .pts / .trim / .exit  its state
 * Positions in the output are counted from the start (.trim = how much was dropped from the front).
 *
 * On Windows there is no script(1): the shell (PowerShell) runs under `phpxe-desktop pty` (a pseudo-console), which
 * appends to .out itself and reads the size from .size; bin/term.php touches .beat every second while it lives
 * (asking Windows whether a process exists costs a program start each time).
 */
final class Terminals
{
    public const MAX_OUT = 8 * 1024 * 1024;
    public const TAIL = 1024 * 1024;
    public const MAX_OPEN = 12;

    public function __construct(private string $dir)
    {
        @mkdir($dir, 0700, true);
    }

    public function Start(string $cwd, string $title, ?string $project, int $cols = 100, int $rows = 30): array
    {
        if (!is_dir($cwd))
            throw new \InvalidArgumentException("$cwd isn't there.");
        $windows = \Phpxe\Desktop\Places::IsWindows();
        $pty = $windows ? Proc::Which('phpxe-desktop') : null;
        if ($windows && $pty === null)
            throw new \RuntimeException('The terminal needs the phpxe-desktop command: run its installer again.');
        if (!$windows && Proc::Which('script') === null)
            throw new \RuntimeException('The terminal needs the script command (util-linux).');
        if (count(array_filter($this->List(), fn($t) => $t['alive'])) >= self::MAX_OPEN)
            throw new \InvalidArgumentException('That\'s a lot of terminals: close some first.');
        $id = 't' . gmdate('His') . bin2hex(random_bytes(4));
        $base = "$this->dir/$id";
        $spec = [
            'id' => $id, 'cwd' => $cwd, 'title' => $title, 'project' => $project, 'started' => time(),
            'cols' => max(20, min(500, $cols)), 'rows' => max(5, min(200, $rows)),
            'shell' => $windows ? self::WindowsShell() : self::Shell(),
            'env' => Proc::Env(['TERM' => 'xterm-256color', 'COLORTERM' => 'truecolor', 'XE_DEVELOPER' => '1', 'NO_COLOR' => '']),
        ];
        unset($spec['env']['NO_COLOR'], $spec['env']['COMPOSER_NO_INTERACTION']);
        if ($windows)
        {
            $spec['pty'] = $pty;
            file_put_contents("$base.size", "{$spec['cols']} {$spec['rows']}");
        }
        file_put_contents("$base.json", json_encode($spec, JSON_UNESCAPED_SLASHES));
        touch("$base.out");
        touch("$base.in");
        if ($windows)
        {
            if (!Proc::Detach(Proc::Script(dirname(__DIR__) . '/bin/term.php', "$base.json"), null, "$base.err"))
                throw new \RuntimeException('The terminal couldn\'t start.');
            $this->Prune();
            return $this->Info($id);
        }
        $setsid = Proc::Which('setsid');
        $runner = dirname(__DIR__) . '/bin/term.php';
        $argv = $setsid ? [$setsid, '-f', ...Proc::Script($runner, "$base.json")] : Proc::Script($runner, "$base.json");
        $p = proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', "$base.err", 'a']], $pipes);
        if (!is_resource($p))
            throw new \RuntimeException('The terminal couldn\'t start.');
        if ($setsid)
            proc_close($p);
        $this->Prune();
        return $this->Info($id);
    }

    public static function Shell(): string
    {
        $shell = (string)getenv('SHELL');
        if ($shell === '' || !is_executable($shell))
        {
            $entry = function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid()) : null;
            $shell = $entry['shell'] ?? '';
        }
        return $shell !== '' && is_executable($shell) ? $shell : (is_executable('/bin/bash') ? '/bin/bash' : '/bin/sh');
    }

    /** PowerShell 7 when it's installed, else the PowerShell every Windows has, else the command prompt. */
    public static function WindowsShell(): string
    {
        return Proc::Which('pwsh') ?? Proc::Which('powershell') ?? ((string)getenv('COMSPEC') ?: 'cmd.exe');
    }

    /**
     * What bin/term.php runs on Windows: the shell under phpxe-desktop's pseudo-console, which writes to $base.out
     * and follows $base.size.
     * @return list<string>
     */
    public static function PtyCommand(array $spec, string $base): array
    {
        $shell = (string)$spec['shell'];
        $args = preg_match('~(^|[\\\\/])(pwsh|powershell)(\.exe)?$~i', $shell) ? ['-NoLogo'] : [];
        return [(string)$spec['pty'], 'pty', '--cols', (string)$spec['cols'], '--rows', (string)$spec['rows'], '--size', "$base.size", '--out', "$base.out", '--', $shell, ...$args];
    }

    /** Whether the keeper (bin/term.php) of a terminal lives: its process on Linux, a fresh .beat on Windows. */
    public static function Living(string $base, int $pid, ?bool $windows = null): bool
    {
        if ($windows ?? \Phpxe\Desktop\Places::IsWindows())
        {
            clearstatcache(true, "$base.beat");
            return time() - (int)@filemtime("$base.beat") <= 6;
        }
        return $pid > 0 && Jobs::Alive($pid);
    }

    public function Info(string $id): ?array
    {
        if (!preg_match('/^t\d{6}[0-9a-f]{8}$/', $id) || !is_file("$this->dir/$id.json"))
            return null;
        $spec = json_decode((string)file_get_contents("$this->dir/$id.json"), true) ?: [];
        unset($spec['env']);
        $pid = (int)@file_get_contents("$this->dir/$id.pid");
        $starting = $pid === 0 && time() - (int)($spec['started'] ?? 0) < 10;
        unset($spec['pty']);
        $spec['alive'] = !is_file("$this->dir/$id.exit") && ($starting || self::Living("$this->dir/$id", $pid));
        return $spec;
    }

    /** @return list<array> every terminal, oldest first; with $project only that one's ('' = those of no app) */
    public function List(?string $project = null): array
    {
        $out = [];
        foreach (glob("$this->dir/t*.json") ?: [] as $f)
        {
            $t = $this->Info(basename($f, '.json'));
            if ($t !== null && ($project === null || (string)($t['project'] ?? '') === $project))
                $out[] = $t;
        }
        usort($out, fn($a, $b) => $a['started'] <=> $b['started'] ?: strcmp($a['id'], $b['id']));
        return $out;
    }

    /**
     * What it printed from position $from, waiting up to $wait seconds for something new.
     * @return array{data: string, next: int, alive: bool, reset: bool}  data is raw bytes (the caller encodes it)
     */
    public function Read(string $id, int $from, float $wait = 0): array
    {
        $info = $this->Info($id) ?? throw new \InvalidArgumentException('No such terminal.');
        $out = "$this->dir/$id.out";
        $end = microtime(true) + $wait;
        while (true)
        {
            clearstatcache(true, $out);
            $trim = (int)@file_get_contents("$this->dir/$id.trim");
            $size = (int)@filesize($out);
            $reset = $from < $trim;
            $at = max($from, $trim);
            if ($at < $trim + $size || microtime(true) >= $end || !$this->Info($id)['alive'])
                break;
            usleep(25000);
        }
        $data = '';
        if ($at < $trim + $size)
        {
            $f = fopen($out, 'r');
            fseek($f, $at - $trim);
            $data = (string)fread($f, min(512 * 1024, $trim + $size - $at));
            fclose($f);
        }
        return ['data' => $data, 'next' => $at + strlen($data), 'alive' => $this->Info($id)['alive'], 'reset' => $reset];
    }

    public function Write(string $id, string $data): void
    {
        $info = $this->Info($id) ?? throw new \InvalidArgumentException('No such terminal.');
        if (!$info['alive'])
            throw new \InvalidArgumentException('That terminal has ended.');
        if (strlen($data) > 256 * 1024)
            throw new \InvalidArgumentException('That\'s too much to paste at once.');
        file_put_contents("$this->dir/$id.in", $data, FILE_APPEND | LOCK_EX);
    }

    /** A new size: set on the pseudo-terminal (the kernel tells the program running in it). */
    public function Resize(string $id, int $cols, int $rows): void
    {
        $cols = max(20, min(500, $cols));
        $rows = max(5, min(200, $rows));
        $spec = json_decode((string)@file_get_contents("$this->dir/$id.json"), true);
        if (!is_array($spec))
            return;
        $spec['cols'] = $cols;
        $spec['rows'] = $rows;
        file_put_contents("$this->dir/$id.json", json_encode($spec, JSON_UNESCAPED_SLASHES));
        if (is_file("$this->dir/$id.size"))
            file_put_contents("$this->dir/$id.size", "$cols $rows");
        $pts = trim((string)@file_get_contents("$this->dir/$id.pts"));
        if (preg_match('~^/dev/pts/\d+$~', $pts))
            Proc::Run(['stty', '-F', $pts, 'rows', (string)$rows, 'cols', (string)$cols], null, 5);
    }

    public function Close(string $id): void
    {
        if ($this->Info($id) === null)
            return;
        $pid = (int)@file_get_contents("$this->dir/$id.pid");
        if ($pid > 1 && Jobs::Alive($pid))
        {
            Jobs::Kill($pid, 'HUP');
            for ($i = 0; $i < 20 && Jobs::Alive($pid); $i++)
                usleep(50000);
            if (Jobs::Alive($pid))
                Jobs::Kill($pid, 'KILL');
        }
        foreach (['json', 'out', 'in', 'pid', 'pts', 'trim', 'exit', 'err', 'size', 'beat'] as $ext)
            @unlink("$this->dir/$id.$ext");
    }

    public function Rename(string $id, string $title): void
    {
        $spec = json_decode((string)@file_get_contents("$this->dir/$id.json"), true);
        if (!is_array($spec))
            throw new \InvalidArgumentException('No such terminal.');
        $spec['title'] = mb_substr(trim(preg_replace('/[\x00-\x1F]/', '', $title) ?? ''), 0, 40) ?: $spec['title'];
        file_put_contents("$this->dir/$id.json", json_encode($spec, JSON_UNESCAPED_SLASHES));
    }

    /** Ended terminals older than a day go. */
    private function Prune(): void
    {
        foreach ($this->List() as $t)
            if (!$t['alive'] && time() - (int)$t['started'] > 86400)
                $this->Close($t['id']);
    }
}
