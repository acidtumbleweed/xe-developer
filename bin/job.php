<?php

// Runs one job (see src/Jobs.php): php bin/job.php <jobs>/<id>.json
// Started in its own session by setsid, its output already going to <id>.log. Runs the steps in order and writes
// <id>.exit with how it ended.

$specFile = $argv[1] ?? '';
$spec = is_file($specFile) ? json_decode((string)file_get_contents($specFile), true) : null;
if (!is_array($spec))
{
    fwrite(STDERR, "No job at $specFile\n");
    exit(2);
}
$base = substr($specFile, 0, -5);
file_put_contents("$base.pid", (string)getmypid());
$log = "$base.log";
$finish = function (array $exit) use ($base) {
    file_put_contents("$base.exit", json_encode($exit + ['at' => time()], JSON_UNESCAPED_SLASHES));
};

$steps = $spec['steps'] ?? [];
// A step with keep_going (e.g. one app of Fetch all) that fails is counted, and the next step runs anyway.
$failedSteps = [];
foreach ($steps as $i => $step)
{
    $label = $step['label'] ?? implode(' ', $step['argv'] ?? []);
    file_put_contents($log, ($i ? "\n" : '') . "▶ $label\n", FILE_APPEND);
    // A file to write (e.g. a manifest into a folder an earlier step made).
    if (isset($step['write']))
    {
        // Its folder is made when it isn't there yet (a new site's pages/, public/…: no earlier step makes them).
        $dir = dirname($step['write']['path']);
        $ok = (is_dir($dir) || @mkdir($dir, 0775, true)) && @file_put_contents($step['write']['path'], $step['write']['content']) !== false;
        $why = $ok ? '' : ': ' . preg_replace('/^\w+\(.*?\): /', '', error_get_last()['message'] ?? 'unknown error');
        file_put_contents($log, $ok ? "Wrote {$step['write']['path']}\n" : "Couldn't write {$step['write']['path']}$why\n", FILE_APPEND);
        if (!$ok)
        {
            $finish(['code' => 1, 'step' => $i]);
            exit(1);
        }
        continue;
    }
    $cwd = $step['cwd'] ?? null;
    if ($cwd !== null && !is_dir($cwd))
    {
        file_put_contents($log, "The folder $cwd isn't there.\n", FILE_APPEND);
        $finish(['code' => 1, 'step' => $i]);
        exit(1);
    }
    $io = [0 => ['file', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']];
    $p = @proc_open($step['argv'], $io, $pipes, $cwd, $spec['env'] ?? null);
    if (!is_resource($p))
    {
        file_put_contents($log, "Couldn't start {$step['argv'][0]}: is it installed?\n", FILE_APPEND);
        $finish(['code' => 127, 'step' => $i]);
        exit(1);
    }
    $code = proc_close($p);
    if ($code !== 0 && !empty($step['keep_going']))
    {
        file_put_contents($log, "\n✗ That ended with code $code: going on with the rest.\n", FILE_APPEND);
        $failedSteps[] = $label;
        continue;
    }
    if ($code !== 0)
    {
        file_put_contents($log, "\n✗ That ended with code $code.\n", FILE_APPEND);
        $finish(['code' => $code, 'step' => $i]);
        exit(1);
    }
}
if ($failedSteps !== [])
{
    file_put_contents($log, "\n✗ " . count($failedSteps) . " of " . count($steps) . " didn't work:\n  " . implode("\n  ", $failedSteps) . "\n", FILE_APPEND);
    $finish(['code' => 1, 'failed' => $failedSteps]);
    exit(1);
}
file_put_contents($log, "\n✓ Done.\n", FILE_APPEND);
$finish(['code' => 0]);
