<?php

// Keeps one terminal (see src/Terminals.php): php bin/term.php <terms>/<id>.json
// Runs your shell under script(1), which gives it a real pseudo-terminal; its output goes straight to <id>.out,
// and what you type (appended to <id>.in by the app) is fed to it. Ends when the shell does.
// On Windows the shell runs under `phpxe-desktop pty` instead (a pseudo-console that writes <id>.out itself and
// follows <id>.size), and this keeper touches <id>.beat every second to say it lives.

$specFile = $argv[1] ?? '';
$spec = is_file($specFile) ? json_decode((string)file_get_contents($specFile), true) : null;
if (!is_array($spec))
    exit(2);
$base = substr($specFile, 0, -5);
file_put_contents("$base.pid", (string)getmypid());

$env = $spec['env'] ?? [];
$env['SHELL'] = $spec['shell'];
$windows = PHP_OS_FAMILY === 'Windows';
if ($windows)
{
    require dirname(__DIR__) . '/vendor/autoload.php';
    touch("$base.beat");
    $p = proc_open(XeDeveloper\Terminals::PtyCommand($spec, $base), [0 => ['pipe', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', "$base.err", 'a']], $pipes, $spec['cwd'], $env, ['bypass_shell' => true]);
}
else
{
    $cmd = ['script', '-q', '-f', '-e', '-c', $spec['shell'], '/dev/null'];
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', "$base.out", 'a'], 2 => ['file', "$base.out", 'a']], $pipes, $spec['cwd'], $env);
}
if (!is_resource($p))
{
    file_put_contents("$base.out", "The shell couldn't start.\r\n", FILE_APPEND);
    file_put_contents("$base.exit", '127');
    exit(1);
}
$scriptPid = proc_get_status($p)['pid'];

/** The shell's pseudo-terminal (/dev/pts/N): script's child's stdin. */
$findPts = function () use ($scriptPid): ?string {
    foreach (glob("/proc/$scriptPid/task/*/children") ?: [] as $f)
        foreach (preg_split('/\s+/', trim((string)@file_get_contents($f))) as $child)
            if ($child !== '' && ($link = @readlink("/proc/$child/fd/0")) && preg_match('~^/dev/pts/\d+$~', $link))
                return $link;
    return null;
};

$in = "$base.in";
$read = 0;
$pts = null;
$tries = 0;
$beat = time();
while (true)
{
    $status = proc_get_status($p);
    if (!$status['running'])
        break;
    if ($windows && time() !== $beat)
    {
        $beat = time();
        touch("$base.beat");
    }

    // Its size, as soon as the pseudo-terminal is there.
    if (!$windows && $pts === null && $tries++ < 200 && ($pts = $findPts()) !== null)
    {
        file_put_contents("$base.pts", $pts);
        $now = json_decode((string)@file_get_contents($specFile), true) ?: $spec;
        $q = proc_open(['stty', '-F', $pts, 'rows', (string)$now['rows'], 'cols', (string)$now['cols']], [], $x);
        if (is_resource($q))
            proc_close($q);
    }

    // What was typed.
    clearstatcache(true, $in);
    $size = (int)@filesize($in);
    if ($size > $read)
    {
        $f = fopen($in, 'r');
        fseek($f, $read);
        $data = (string)fread($f, $size - $read);
        fclose($f);
        $read += strlen($data);
        fwrite($pipes[0], $data);
        fflush($pipes[0]);
        if ($read > 1024 * 1024 && $size === $read)
        {
            // Start the input file again once it's all been read.
            $fh = fopen($in, 'c');
            if (flock($fh, LOCK_EX))
            {
                clearstatcache(true, $in);
                if ((int)filesize($in) === $read)
                {
                    ftruncate($fh, 0);
                    $read = 0;
                }
                flock($fh, LOCK_UN);
            }
            fclose($fh);
        }
        continue;
    }

    // Keep the output file from growing without end: keep its last part.
    clearstatcache(true, "$base.out");
    $outSize = (int)@filesize("$base.out");
    if ($outSize > 8 * 1024 * 1024)
    {
        $keep = 1024 * 1024;
        $fh = fopen("$base.out", 'r+');
        fseek($fh, $outSize - $keep);
        $tail = (string)fread($fh, $keep);
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, $tail);
        fclose($fh);
        file_put_contents("$base.trim", (string)((int)@file_get_contents("$base.trim") + $outSize - strlen($tail)));
    }
    usleep(12000);
}
fclose($pipes[0]);
// (Windows: the code proc_get_status saw when it ended; proc_close no longer has it.)
$code = $windows ? (int)($status['exitcode'] ?? 0) : proc_close($p);
if ($windows)
    proc_close($p);
file_put_contents("$base.out", "\r\n\x1b[2m[The shell ended" . ($code > 0 ? " with code $code" : '') . ". Close this tab, or open a new one.]\x1b[0m\r\n", FILE_APPEND);
file_put_contents("$base.exit", (string)$code);
