<?php

namespace XeDeveloper;

use Phpxe\Desktop\Desktop;
use Phpxe\Desktop\DesktopException;
use Phpxe\Desktop\Places;

/**
 * Running programs: always an argument list (never a shell string), in an environment without this app's own
 * PHPXE_* variables (so an app started from here doesn't think it's xe-developer), with ~/.local/bin and Composer's
 * global bin on the PATH (a window started from the desktop's menu often has a short PATH; on Windows phpxe-desktop's
 * bin folder and %APPDATA%\Composer\vendor\bin).
 */
final class Proc
{
    /** @return array<string, string> */
    public static function Env(array $extra = []): array
    {
        $env = [];
        foreach (getenv() as $k => $v)
            if (!str_starts_with((string)$k, 'PHPXE_'))
                $env[$k] = $v;
        // Windows spells it Path: keep the name it has.
        $pathKey = 'PATH';
        if (Places::IsWindows())
            foreach (array_keys($env) as $k)
                if (strcasecmp((string)$k, 'PATH') === 0)
                    $pathKey = (string)$k;
        $home = Places::Home();
        $path = array_filter(explode(PATH_SEPARATOR, (string)($env[$pathKey] ?? '/usr/local/bin:/usr/bin:/bin')));
        if (Places::IsWindows())
            $extraDirs = [Places::BinDir(), (string)getenv('APPDATA') . '\\Composer\\vendor\\bin'];
        else
            $extraDirs = [...($home === '' ? [] : ["$home/.local/bin", "$home/.config/composer/vendor/bin", "$home/.composer/vendor/bin"]), '/usr/local/bin', '/usr/bin', '/bin'];
        foreach ($extraDirs as $dir)
            if (!in_array($dir, $path, true))
                $path[] = $dir;
        // A Windows install has no php on the PATH (the installer registers a runtime instead): what a project's
        // commands call as `php` (composer test, Composer's .bat proxies) is the registered PHP, else this app's own.
        // (Searched on the list built so far: Which() without a path would build this environment again, without end.)
        if (Places::IsWindows() && self::Which('php', implode(PATH_SEPARATOR, $path)) === null)
            $path[] = dirname(Runtimes::DefaultPhp() ?? PHP_BINARY);
        $env[$pathKey] = implode(PATH_SEPARATOR, $path);
        // Inside a built xe-developer, the launcher set these for the bundled PHP: your shells and builds get your own.
        if (($rt = self::BundledRuntime()) !== null)
        {
            if (($env['PHP_INI_SCAN_DIR'] ?? null) === '')
                unset($env['PHP_INI_SCAN_DIR']);
            if (isset($env['LD_LIBRARY_PATH']))
            {
                $libs = array_filter(explode(':', $env['LD_LIBRARY_PATH']), fn($d) => $d !== '' && !str_starts_with($d, "$rt/"));
                if ($libs)
                    $env['LD_LIBRARY_PATH'] = implode(':', $libs);
                else
                    unset($env['LD_LIBRARY_PATH']);
            }
        }
        $env['COMPOSER_NO_INTERACTION'] = '1';
        $env['NO_COLOR'] = '1';
        return array_merge($env, $extra);
    }

    /** The runtime folder when this PHP is one bundled inside a built app (bin/php next to runtime.json), else null. */
    public static function BundledRuntime(): ?string
    {
        $rt = dirname(PHP_BINARY, 2);
        return is_file("$rt/runtime.json") ? $rt : null;
    }

    /**
     * How to start this same PHP for our own scripts (bin/job.php, bin/term.php, bin/fetch-php.php): a bundled one
     * needs its php.ini, extension folder and libraries (what the launcher gives it), which Env() leaves out.
     */
    public static function PhpArgv(): array
    {
        $rt = self::BundledRuntime();
        if ($rt === null)
            return [PHP_BINARY];
        // Windows has no env command (and its PHP looks in no scan folder of its own): the options below are enough.
        $argv = Places::IsWindows() ? [] : ['env', 'PHP_INI_SCAN_DIR='];
        if (!Places::IsWindows() && is_dir("$rt/lib"))
            $argv[] = "LD_LIBRARY_PATH=$rt/lib";
        $argv[] = PHP_BINARY;
        return is_file("$rt/php.ini")
            ? [...$argv, '-c', "$rt/php.ini", '-d', "extension_dir=$rt/ext"]
            : [...$argv, '-n'];
    }

    /**
     * How to run one of our own PHP scripts with $args. A built xe-developer keeps its code in a phar (build.protect
     * pack), and PHP can't start a phar:// path as its script, so that one is require'd from -r ($argv as usual).
     */
    public static function Script(string $file, string ...$args): array
    {
        if (!str_starts_with($file, 'phar://'))
            return [...self::PhpArgv(), $file, ...$args];
        return [...self::PhpArgv(), '-r', '$argv = array_slice($argv, 1); $_SERVER["argv"] = $argv; require $argv[0];', '--', $file, ...$args];
    }

    /** The php for building your apps: the one on your PATH, else phpxe-desktop's runtime, else this one. */
    public static function AppPhp(): array
    {
        $php = self::Which('php') ?? Runtimes::DefaultPhp();
        return $php !== null ? [$php] : self::PhpArgv();
    }

    /** The full path of a program on the PATH above (on Windows also as .exe, .cmd or .bat), or null. */
    /** The program's file on $path (PATH_SEPARATOR-joined; default: the PATH Env() gives programs), else null. */
    public static function Which(string $name, ?string $path = null, ?bool $windows = null): ?string
    {
        $windows ??= Places::IsWindows();
        if (str_contains($name, '/') || str_contains($name, '\\'))
            return Places::Runs($name) ? $name : null;
        if ($path === null)
        {
            $env = self::Env();
            $path = $env['PATH'] ?? $env['Path'] ?? '';
        }
        $names = $windows && !preg_match('~\.(exe|cmd|bat)$~i', $name) ? ["$name.exe", "$name.cmd", "$name.bat"] : [$name];
        foreach (explode(PATH_SEPARATOR, $path) as $dir)
            foreach ($names as $n)
                if ($dir !== '' && Places::Runs($f = rtrim($dir, '/\\') . Places::Sep() . $n))
                    return $f;
        return null;
    }

    /**
     * Starts a program that goes on without us (a job's runner, xe-deploy): on Linux in its own session (setsid -f),
     * on Windows through the launcher (Desktop::Start: a program PHP starts itself there dies with the app) or, outside
     * the app, in a process group of its own. Its stderr goes to $errFile when given, else nowhere. False when it
     * couldn't start.
     */
    public static function Detach(array $argv, ?string $cwd = null, ?string $errFile = null): bool
    {
        $null = Places::Null();
        $io = [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $errFile ?? $null, 'a']];
        if (Places::IsWindows())
        {
            if (Desktop::IsDesktop())
            {
                try
                {
                    return Desktop::Start($argv[0], array_slice($argv, 1), $cwd) > 0;
                }
                catch (DesktopException)
                {
                    return false;
                }
            }
            $p = @proc_open($argv, $io, $pipes, $cwd, self::Env(), ['bypass_shell' => true, 'create_process_group' => true]);
            return is_resource($p);
        }
        $setsid = self::Which('setsid');
        $p = @proc_open($setsid ? [$setsid, '-f', ...$argv] : $argv, $io, $pipes, $cwd, self::Env());
        if (!is_resource($p))
            return false;
        if ($setsid)
            proc_close($p);       // setsid -f has already handed it on
        return true;
    }

    /**
     * The same command, as Windows can start it. Windows starts a name as it is written only when it is an .exe:
     * Composer there is composer.bat and a package's command is vendor/bin/<name>.bat, so `['composer', 'build']` and
     * `['vendor/bin/phpxe', …]` as they stand "aren't installed". A bare name (`composer`) becomes the file Which()
     * finds on $path (default: Env()'s); a name with a folder and no extension becomes the .exe/.cmd/.bat beside it,
     * looked for from $cwd. Anything else is left alone, as is everything on other systems. ($windows is for tests.)
     * @param list<string> $argv
     * @return list<string>
     */
    public static function Startable(array $argv, ?string $path = null, ?string $cwd = null, ?bool $windows = null): array
    {
        $name = (string)($argv[0] ?? '');
        if (!($windows ?? Places::IsWindows()) || $name === '' || preg_match('~\.(exe|cmd|bat|com)$~i', $name))
            return $argv;
        if (!preg_match('~[/\\\\]~', $name))
        {
            if (($file = self::Which($name, $path, true)) !== null)
                $argv[0] = $file;
            return $argv;
        }
        $from = Paths::IsAbsolute($name) || $cwd === null ? $name : rtrim($cwd, '/\\') . '/' . $name;
        foreach (['.exe', '.cmd', '.bat'] as $ext)
            if (is_file($from . $ext))
            {
                $argv[0] = $from . $ext;
                break;
            }
        return $argv;
    }

    /**
     * Runs a program and waits (at most $timeout seconds, then it's stopped).
     * @param list<string> $argv
     * @return array{code: int, out: string, timedOut: bool}
     */
    public static function Run(array $argv, ?string $cwd = null, int $timeout = 60, array $env = [], ?string $input = null): array
    {
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]];
        $env = self::Env($env);
        $p = @proc_open(self::Startable($argv, $env['PATH'] ?? $env['Path'] ?? '', $cwd), $spec, $pipes, $cwd, $env);
        if (!is_resource($p))
            return ['code' => 127, 'out' => "Couldn't start {$argv[0]}.", 'timedOut' => false];
        if ($input !== null)
            fwrite($pipes[0], $input);
        fclose($pipes[0]);
        // Windows can't select() on a pipe: PHP's reads there wait for data on their own, a while at most.
        $select = !Places::IsWindows();
        if ($select)
            stream_set_blocking($pipes[1], false);
        $out = '';
        $end = microtime(true) + $timeout;
        $timedOut = false;
        while (true)
        {
            $read = [$pipes[1]];
            $w = $e = null;
            if (!$select || @stream_select($read, $w, $e, 0, 200000))
            {
                $chunk = fread($pipes[1], 65536);
                if ($chunk !== false)
                    $out .= $chunk;
            }
            if (feof($pipes[1]))
                break;
            if (microtime(true) > $end)
            {
                $timedOut = true;
                proc_terminate($p);
                break;
            }
        }
        fclose($pipes[1]);
        $code = proc_close($p);
        if ($timedOut)
            $out .= "\n(stopped after {$timeout} s)";
        return ['code' => $timedOut ? 124 : $code, 'out' => self::Plain($out), 'timedOut' => $timedOut];
    }

    /**
     * Runs several programs at the same time (at most $atOnce together) and waits for them all; each result is like
     * Run()'s, in the order given. For many short calls to the same service (gh asking GitHub about every repository).
     * @param list<list<string>> $argvs
     * @return list<array{code: int, out: string, timedOut: bool}>
     */
    public static function RunMany(array $argvs, int $timeout = 60, array $env = [], int $atOnce = 12): array
    {
        // Windows can't select() on pipes: one after the other there.
        if (Places::IsWindows())
            return array_values(array_map(fn($argv) => self::Run($argv, null, $timeout, $env), $argvs));
        $results = [];
        $env = self::Env($env);
        foreach (array_chunk($argvs, max(1, $atOnce), true) as $chunk)
        {
            $live = [];
            foreach ($chunk as $i => $argv)
            {
                $p = @proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $env);
                if (!is_resource($p))
                {
                    $results[$i] = ['code' => 127, 'out' => "Couldn't start {$argv[0]}.", 'timedOut' => false];
                    continue;
                }
                fclose($pipes[0]);
                stream_set_blocking($pipes[1], false);
                $live[$i] = ['p' => $p, 'pipe' => $pipes[1], 'out' => ''];
            }
            $end = microtime(true) + $timeout;
            while ($live)
            {
                $read = array_map(fn($l) => $l['pipe'], $live);
                $w = $e = null;
                if (@stream_select($read, $w, $e, 0, 200000))
                    foreach ($live as $i => &$l)
                        if (in_array($l['pipe'], $read, true) && ($chunkRead = fread($l['pipe'], 65536)) !== false)
                            $l['out'] .= $chunkRead;
                unset($l);
                $late = microtime(true) > $end;
                foreach ($live as $i => $l)
                {
                    if (!feof($l['pipe']) && !$late)
                        continue;
                    if ($late)
                        proc_terminate($l['p']);
                    fclose($l['pipe']);
                    $code = proc_close($l['p']);
                    $results[$i] = ['code' => $late ? 124 : $code, 'out' => self::Plain($l['out'] . ($late ? "\n(stopped after {$timeout} s)" : '')), 'timedOut' => $late];
                    unset($live[$i]);
                }
            }
        }
        ksort($results);
        return array_values($results);
    }

    /** Output without terminal colours and carriage-return redraws. */
    public static function Plain(string $s): string
    {
        $s = preg_replace('/\x1B\[[0-9;?]*[ -\/]*[@-~]|\x1B\][^\x07]*\x07/', '', $s) ?? $s;
        // A line redrawn with \r (a progress bar): keep what it says last.
        return preg_replace('/[^\n]*\r(?!\n)/', '', $s) ?? $s;
    }

    /** "vendor/bin/phpxe build pages --x=1" → an argument list (quotes respected; no shell features). */
    public static function Split(string $command): array
    {
        preg_match_all('/"((?:\\\\.|[^"\\\\])*)"|\'([^\']*)\'|(\S+)/', $command, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $part)
            $out[] = isset($part[3]) && $part[3] !== '' ? $part[3] : (($part[2] ?? '') !== '' ? $part[2] : stripcslashes($part[1]));
        return $out;
    }
}
