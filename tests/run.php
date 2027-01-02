<?php

/**
 * xe-developer's tests: plain PHP, no framework (composer test). Everything runs in a temp folder with HOME and the
 * XDG folders pointed there, so nothing touches your real git config, runtimes or apps.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use XeDeveloper\{Activity, AiError, Assistant, Git, GitHub, Installs, Jobs, Marketplace, Paths, Plugins, Proc, Projects, Runtimes, Signing, Store, Terminals, Tool};
use Phpxe\Desktop\Places;

$tmp = sys_get_temp_dir() . '/xd-tests-' . bin2hex(random_bytes(4));
mkdir("$tmp/home", 0777, true);
putenv("HOME=$tmp/home");
putenv("XDG_DATA_HOME=$tmp/home/.local/share");
putenv("XDG_CONFIG_HOME=$tmp/home/.config");
putenv('GIT_CONFIG_NOSYSTEM=1');
// On Windows the library reads the profile folders, not HOME/XDG_*: those under $tmp too, and never this computer's.
if (Places::IsWindows())
    foreach (['USERPROFILE' => "$tmp/home", 'APPDATA' => "$tmp/home/AppData/Roaming", 'LOCALAPPDATA' => "$tmp/home/AppData/Local", 'ProgramData' => "$tmp/ProgramData", 'ProgramFiles' => "$tmp/Program Files"] as $k => $v)
        putenv("$k=$v");
if (!str_starts_with(Places::ToolConfig(), $tmp) || !str_starts_with(Places::AppsDir(), $tmp))
{
    fwrite(STDERR, 'The tests would touch this computer\'s own phpxe-desktop folders (' . Places::ToolConfig() . "): stopping.\n");
    exit(2);
}
register_shutdown_function(function () use ($tmp) {
    if (str_starts_with($tmp, sys_get_temp_dir() . '/xd-tests-'))
        rm_rf($tmp);
});

$passed = 0;
$failed = [];
$skipped = 0;
function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try
    {
        $fn();
        $passed++;
        echo "✓ $name\n";
    }
    catch (Throwable $e)
    {
        $failed[] = $name;
        echo "✗ $name\n    " . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
    }
}
function check(bool $ok, string $what = 'check failed'): void
{
    if (!$ok)
        throw new RuntimeException($what);
}

/** A test that needs a POSIX shell or Linux's layout: run on Linux, noted and left out on Windows. */
function linux_test(string $name, callable $fn): void
{
    global $skipped;
    if (Places::IsWindows())
    {
        $skipped++;
        echo "- $name (Linux only)\n";
        return;
    }
    test($name, $fn);
}

/** Removes a folder and everything in it (there's no rm -rf on Windows). */
function rm_rf(string $path): void
{
    if (is_link($path) || is_file($path))
    {
        @unlink($path);
        return;
    }
    if (!is_dir($path))
        return;
    foreach (scandir($path) ?: [] as $n)
        if ($n !== '.' && $n !== '..')
            rm_rf("$path/$n");
    @rmdir($path);
}
function same(mixed $want, mixed $got, string $what = ''): void
{
    if ($want !== $got)
        throw new RuntimeException(($what ? "$what: " : '') . 'wanted ' . json_encode($want) . ', got ' . json_encode($got));
}
function throws(callable $fn, string $like = ''): void
{
    try
    {
        $fn();
    }
    catch (Throwable $e)
    {
        if ($like !== '' && !str_contains($e->getMessage(), $like))
            throw new RuntimeException("threw \"{$e->getMessage()}\", wanted something like \"$like\"");
        return;
    }
    throw new RuntimeException('it should have refused');
}

// region basics

test('Proc::Split keeps quoted words together', function () {
    same(['vendor/bin/phpxe', 'build', 'pages', '--config=phpxe.json'], Proc::Split('vendor/bin/phpxe build pages --config=phpxe.json'));
    same(['echo', 'a b', "c'd"], Proc::Split("echo 'a b' \"c'd\""));
});

test('Proc::Startable names the file Windows can start: composer.bat for composer, vendor/bin/<name>.bat', function () use ($tmp) {
    $bin = "$tmp/startable/bin";
    $app = "$tmp/startable/app";
    mkdir($bin, 0775, true);
    mkdir("$app/vendor/bin", 0775, true);
    foreach (["$bin/composer.bat", "$app/vendor/bin/phpxe.bat"] as $f)
    {
        file_put_contents($f, "@echo off\n");
        chmod($f, 0755);
    }
    file_put_contents("$app/vendor/bin/phpxe", "#!/usr/bin/env php\n");
    $sep = DIRECTORY_SEPARATOR;
    // Windows: a bare name is the file on the path, whatever its extension (it starts only .exe by name).
    same(["$bin{$sep}composer.bat", 'build'], Proc::Startable(['composer', 'build'], $bin, $app, true));
    same(['nowhere', 'x'], Proc::Startable(['nowhere', 'x'], $bin, $app, true), 'not found: left for the "couldn\'t start" message');
    // A package's command: the .bat Composer wrote beside the script.
    same(["$app/vendor/bin/phpxe.bat", 'build', 'pages'], Proc::Startable(['vendor/bin/phpxe', 'build', 'pages'], $bin, $app, true));
    same(['vendor/bin/none', 'x'], Proc::Startable(['vendor/bin/none', 'x'], $bin, $app, true));
    // Already a file Windows starts, or a full path: as written.
    same(['C:\\php\\php.exe', '-v'], Proc::Startable(['C:\\php\\php.exe', '-v'], $bin, $app, true));
    same(['composer.bat', 'build'], Proc::Startable(['composer.bat', 'build'], $bin, $app, true));
    // Other systems start names and scripts themselves.
    same(['composer', 'build'], Proc::Startable(['composer', 'build'], $bin, $app, false));
    same(['vendor/bin/phpxe', 'build'], Proc::Startable(['vendor/bin/phpxe', 'build'], $bin, $app, false));
    same([], Proc::Startable([], $bin, $app, true));
    // The job console is asked for by its own selector: the project page's root also carries data-console.
    $js = file_get_contents(__DIR__ . '/../public/js/ui.js') . file_get_contents(__DIR__ . '/../public/js/assistant.js') . file_get_contents(__DIR__ . '/../public/js/run.js');
    check(!str_contains($js, "qs('[data-console]')"), 'the console is found with CONSOLE, never [data-console] alone');
});

test('Proc::Which searches the path it is given; Env() never searches through itself', function () use ($tmp) {
    same(null, Proc::Which('php', ''), 'nowhere to look');
    same(null, Proc::Which('php', "$tmp/empty-bin"));
    same(PHP_BINARY, Proc::Which(basename(PHP_BINARY), "$tmp/empty-bin" . PATH_SEPARATOR . dirname(PHP_BINARY)));
    // Env() looks for php on the list it has built, never through Which()'s default (which builds Env(): on Windows
    // with no php on the PATH the two called each other until the memory ran out).
    $code = file_get_contents(__DIR__ . '/../src/Proc.php');
    $env = substr($code, strpos($code, 'function Env('), strpos($code, 'function BundledRuntime(') - strpos($code, 'function Env('));
    check(!preg_match('~Which\(\'php\'\)~', $env), 'Env() calls Which with a path');
});

test('Proc::Env drops the launcher\'s PHPXE_ variables', function () {
    putenv('PHPXE_TOKEN=secret');
    check(!isset(Proc::Env()['PHPXE_TOKEN']), 'PHPXE_TOKEN leaked');
    putenv('PHPXE_TOKEN');
});

test('Projects::Resolve stays inside the app', function () use ($tmp) {
    mkdir("$tmp/app/pages", 0777, true);
    file_put_contents("$tmp/app/pages/index.html", 'x');
    check(Projects::Resolve("$tmp/app", 'pages/index.html') !== null);
    check(Projects::Resolve("$tmp/app", 'pages/new.html') !== null, 'a new file inside should resolve');
    same(null, Projects::Resolve("$tmp/app", '../escape.html'));
    same("$tmp/app/etc/passwd", Projects::Resolve("$tmp/app", '/etc/passwd'), 'a leading / still means inside the app');
    same(null, Projects::Resolve("$tmp/app", 'vendor/autoload.php'));
    same('C:/dev/app/icon.png', Projects::Slashes('C:\\dev\\app\\icon.png', true), 'Windows real paths are compared with forward slashes');
    same('/a\\b', Projects::Slashes('/a\\b', false));
    if (!Places::IsWindows()) // a symlink there needs a privilege
    {
        symlink('/etc', "$tmp/app/out");
        same(null, Projects::Resolve("$tmp/app", 'out/passwd'), 'a symlink out');
    }
});

test('Projects::Write refuses a file changed since it was read', function () use ($tmp) {
    $mtime = filemtime("$tmp/app/pages/index.html");
    Projects::Write("$tmp/app", 'pages/index.html', 'one', $mtime);
    same('one', file_get_contents("$tmp/app/pages/index.html"));
    touch("$tmp/app/pages/index.html", time() + 5);
    throws(fn() => Projects::Write("$tmp/app", 'pages/index.html', 'two', $mtime));
});

test('Projects::Errors reads phpxe\'s file:line:col', function () use ($tmp) {
    $e = Projects::Errors('phpxe: </layout> found, but <if> (opened at 3:1) is still open (pages/index.html:5:1)', "$tmp/app");
    same('pages/index.html', $e[0]['file'] ?? null);
    same(5, $e[0]['line'] ?? null);
});

test('Run and build options become the right command lines', function () use ($tmp) {
    $run = Projects::RunArgv('/x/phpxe-desktop', '/a', ['runtime' => 'php-8.3-static', 'args' => '--debug "two words"']);
    same(['/x/phpxe-desktop', 'run', '/a', '--runtime', 'php-8.3-static', '--debug', 'two words'], $run);
    $o = ['mode' => 'system', 'runtime' => 'ignored', 'out' => 'dist/x', 'skipBefore' => true, 'install' => false];
    same(['/x/phpxe-desktop', 'build', '/a', '--mode', 'system', '-o', '/a/dist/x', '--skip-before'], Projects::BuildArgv('/x/phpxe-desktop', '/a', $o));
    $o = ['mode' => '', 'runtime' => '', 'out' => '', 'skipBefore' => false, 'install' => false, 'protect' => 'pack', 'sign' => true];
    same(['/x/phpxe-desktop', 'build', '/a', '--protect', 'pack', '--sign', Signing::KeyFile()], Projects::BuildArgv('/x/phpxe-desktop', '/a', $o));
    same('/a/dist/my-app', Projects::BuiltFile(['path' => '/a', 'manifest' => ['name' => 'My App!']], ['out' => '']));
    same('/a/dist/mine', Projects::BuiltFile(['path' => '/a', 'manifest' => ['name' => 'X', 'install' => ['command' => 'mine']]], ['out' => '']));
});

linux_test('A prepared project (xe-journal: no composer.json, bin/prepare.sh makes app/) installs, runs, builds and checks app/', function () use ($tmp) {
    $root = "$tmp/journal";
    mkdir("$root/bin", 0777, true);
    mkdir("$root/themes/journal", 0777, true);
    file_put_contents("$root/phpxe-desktop.json", json_encode(['id' => 'com.example.journal', 'name' => 'Journal', 'version' => '1.0.0', 'install' => ['command' => 'journal']]));
    // The script lays the app out in app/ the way xe-journal's does: the project's parts over a base, then vendor/.
    file_put_contents("$root/bin/prepare.sh", "#!/usr/bin/env bash\nset -e\ncd \"\$(dirname \"\$0\")/..\"\nmkdir -p app/vendor app/themes\ncp phpxe-desktop.json app/\nrm -rf app/themes/journal && cp -R themes/journal app/themes/journal\necho '{\"name\": \"acidtumbleweed/xepress\"}' > app/composer.json\necho prepared\n");
    chmod("$root/bin/prepare.sh", 0755);
    $p = Projects::Inspect($root);
    same('bin/prepare.sh', $p['prepare']);
    same("$root/app", $p['app']);
    same(false, $p['installed'], 'app/ not made yet');
    same(["$root/bin/prepare.sh"], Projects::PrepareStep($p)['argv']);
    same($root, Projects::PrepareStep($p)['cwd']);
    mkdir("$tmp/plain");
    file_put_contents("$tmp/plain/phpxe-desktop.json", '{"id": "com.example.plain", "name": "Plain"}');
    file_put_contents("$tmp/plain/composer.json", '{}');
    same(null, Projects::PrepareStep(Projects::Inspect("$tmp/plain")), 'an ordinary app has no prepare step');
    same("$tmp/plain", Projects::Inspect("$tmp/plain")['app']);

    $job = Proc::Run(Projects::PrepareStep($p)['argv'], $root, 30);
    same(0, $job['code'], $job['out']);
    $p = Projects::Inspect($root);
    same(true, $p['installed']);
    same('xepress', $p['kind'], 'what kind of app comes from app/composer.json');
    $o = Projects::BUILD_DEFAULTS;
    same(['phpxe-desktop', 'build', "$root/app", '-o', "$root/dist/journal"], Projects::BuildArgv('phpxe-desktop', $root, $o, $p), 'built from app/, into the project\'s dist/');
    same(['phpxe-desktop', 'run', "$root/app"], Projects::RunArgv('phpxe-desktop', $p['app'], Projects::RUN_DEFAULTS));
    same(false, in_array('app', array_column(Projects::Tree($root), 'path'), true), 'app/ is made, not edited: not in the tree');
    same(true, in_array('themes', array_column(Projects::Tree($root), 'path'), true));
});

test('Command-line apps: arguments after --, a line for the terminal, script mode, --phpxe-install', function () use ($tmp) {
    @mkdir("$tmp/cli", 0777, true);
    file_put_contents("$tmp/cli/phpxe-desktop.json", json_encode(['id' => 'com.example.cli', 'name' => 'My Cli', 'kind' => 'console', 'entry' => 'bin/cli.php', 'install' => ['command' => 'mycli']]));
    $project = Projects::Inspect("$tmp/cli");
    same([true, 'mycli'], [$project['console'], $project['command']]);
    same(false, Projects::Inspect("$tmp/app")['console'] ?? false, 'a window app');
    $run = Projects::RunArgv('/x/phpxe-desktop', '/a b', ['runtime' => '', 'args' => 'add "two words" --all'], true);
    same(['/x/phpxe-desktop', 'run', '/a b', '--', 'add', 'two words', '--all'], $run);
    same("/x/phpxe-desktop run '/a b' -- add 'two words' --all", Projects::ShellLine($run));
    same("'\$(rm -rf x)' 'a'\\''b'", Projects::ShellLine(['$(rm -rf x)', "a'b"]), 'quoted for a shell');
    same(['/x/phpxe-desktop', 'build', '/a', '--mode', 'script'], Projects::BuildArgv('/x/phpxe-desktop', '/a', ['mode' => 'script', 'runtime' => 'php-8.3-static', 'out' => '', 'skipBefore' => false]));
    same(["$tmp/cli/dist/mycli", '--phpxe-install'], Projects::InstallArgv($project, ['out' => '']));
    same(['/a/dist/my-app', '--install'], Projects::InstallArgv(['path' => '/a', 'manifest' => ['name' => 'My App']], ['out' => '']));
    $store = new Store("$tmp/store-cli.sqlite");
    same('script', Projects::SaveOptions($store, $project, ['build' => ['mode' => 'script']])['build']['mode']);
    throws(fn() => Projects::SaveOptions($store, ['path' => "$tmp/app"], ['build' => ['mode' => 'script']]), 'bundled or system');
    same(['label' => 'phpxe-desktop new (console)', 'argv' => ['/x/pd', 'new', "$tmp/newcli", '--template', 'console', '--name', 'Cli', '--id', 'com.example.c']],
        Projects::NewSteps('console', "$tmp/newcli", 'Cli', 'com.example.c', '/x/pd')[0]);
    throws(fn() => Projects::NewSteps('console', "$tmp/newcli", 'Cli', 'com.example.c', '/x/pd', '0.3.1'), 'phpxe-desktop 0.4.0 or newer');
    same('/x/pd', Projects::NewSteps('console', "$tmp/newcli", 'Cli', 'com.example.c', '/x/pd', '0.4.0')[0]['argv'][0]);
});

test('Installed on this computer: phpxe-desktop\'s record, xe-market\'s mark, ours; what\'s allowed; the steps; remembered once per job', function () use ($tmp) {
    $store = new Store("$tmp/store-inst.sqlite");
    $root = "$tmp/inst";
    mkdir("$root/vendor", 0777, true);
    file_put_contents("$root/phpxe-desktop.json", json_encode(['id' => 'com.example.inst', 'name' => 'Inst', 'version' => '1.2.0', 'kind' => 'console', 'install' => ['command' => 'inst']]));
    file_put_contents("$root/composer.json", '{}');
    $project = Projects::Inspect($root);
    same(null, Installs::State($store, ['site' => true, 'id' => 'x', 'path' => '/s']), 'a website isn\'t installed');
    $s = Installs::State($store, $project);
    same([false, null, ['install']], [$s['installed'], $s['by'], $s['can']]);
    same(null, Installs::Refusal($s, 'install'));
    check(str_contains((string)Installs::Refusal($s, 'update'), 'isn\'t installed'));
    check(str_contains((string)Installs::Refusal($s, 'frob'), 'Install, update'));
    same(["$root/dist/inst", '--phpxe-install'], Installs::InstallStep($project, Projects::BUILD_DEFAULTS)['argv']);
    // Installed by hand (./inst --phpxe-install): phpxe-desktop's record, nothing of ours.
    $apps = Installs::AppsDir();
    check(str_starts_with($apps, "$tmp/home/"), 'the tests\' own data folder');
    mkdir("$apps/com.example.inst", 0777, true);
    file_put_contents("$apps/com.example.inst/inst", '');
    file_put_contents("$apps/com.example.inst/installed.json", json_encode(['id' => 'com.example.inst', 'version' => '1.1.0', 'file' => "$apps/com.example.inst/inst", 'system' => false, 'files' => [], 'kind' => 'console', 'command' => 'inst']));
    $s = Installs::State($store, $project);
    same([true, 'other', '1.1.0', 'inst', ['update', 'reinstall', 'uninstall']], [$s['installed'], $s['by'], $s['version'], $s['command'], $s['can']]);
    same(['the manifest says 1.2.0 now (installed: 1.1.0)'], $s['changes']);
    check(str_contains((string)Installs::Refusal($s, 'install'), 'installed already'));
    same(null, Installs::Refusal($s, 'reinstall'));
    same(["$apps/com.example.inst/inst", '--phpxe-uninstall', '--phpxe-purge'], Installs::UninstallStep($s, true)['argv']);
    same(["$apps/com.example.inst/inst", '--phpxe-uninstall'], Installs::UninstallStep($s, false)['argv']);
    same(['/x/app', '--uninstall', '--purge'], Installs::UninstallStep(['kind' => 'window', 'file' => '/x/app'], true)['argv']);
    // Ours: a job's `then`, remembered once it worked; what changed since shows.
    Git::Init($root);
    // Committed with a one-off identity: SetIdentity would write the global config the Git test expects empty.
    $commit = fn(string $m) => same(0, Git::Run($root, ['add', '-A'])['code'] + Git::Run($root, ['-c', 'user.name=T', '-c', 'user.email=t@example.com', 'commit', '-q', '-m', $m])['code'], "commit $m");
    $commit('First');
    $then = Installs::Then($project, 'update');
    same([$root, 'com.example.inst', '1.2.0', 'update'], [$then['path'], $then['id'], $then['version'], $then['how']]);
    check(preg_match('/^[0-9a-f]{40}$/', $then['commit']) === 1, 'the commit it was built from');
    Installs::Remember($store, $then, 'job-1');
    same('here', Installs::State($store, $project)['by']);
    file_put_contents("$apps/com.example.inst/installed.json", json_encode(['id' => 'com.example.inst', 'version' => '1.2.0', 'file' => "$apps/com.example.inst/inst", 'kind' => 'console', 'command' => 'inst']));
    same([], Installs::State($store, $project)['changes'], 'installed as it is now: nothing changed');
    file_put_contents("$root/README.md", "x\n");
    same(['uncommitted changes'], Installs::State($store, $project)['changes']);
    $commit('Second');
    same(['1 commit since it was installed'], Installs::State($store, $project)['changes']);
    Installs::Remember($store, ['version' => '9.9.9'] + $then, 'job-1');
    same('1.2.0', $store->Get("install:$root")['version'], 'the same job writes once');
    Installs::Remember($store, ['version' => '9.9.9'] + $then, 'job-2');
    same('9.9.9', $store->Get("install:$root")['version']);
    // xe-market's: left to xe-market, whatever we recorded.
    $market = dirname($apps, 2) . '/' . Installs::MARKET;
    mkdir($market, 0777, true);
    file_put_contents("$market/settings.json", json_encode(['from' => ['com.example.inst' => ['source' => 'https://example.com/x', 'version' => '1.2.0']]]));
    $s = Installs::State($store, $project);
    same(['market', [], []], [$s['by'], $s['can'], $s['changes']]);
    check(str_contains((string)Installs::Refusal($s, 'update'), 'xe-market'));
    check(str_contains((string)Installs::Refusal($s, 'uninstall'), 'xe-market'));
    unlink("$market/settings.json");
    // For everyone (sudo): left alone too.
    file_put_contents("$apps/com.example.inst/installed.json", json_encode(['id' => 'com.example.inst', 'version' => '1.2.0', 'file' => "$apps/com.example.inst/inst", 'system' => true, 'kind' => 'console']));
    $s = Installs::State($store, $project);
    same([true, []], [$s['system'], $s['can']]);
    check(str_contains((string)Installs::Refusal($s, 'update'), 'everyone'));
    // Uninstalled from here: forgotten.
    Installs::Remember($store, ['how' => 'uninstall'] + $then, 'job-3');
    same(null, $store->Get("install:$root"));
    same(null, Installs::Record('com.example.nothing'));
    same(null, Installs::Record('../x'), 'an id, not a path');
});

test('Release files: the GitHub workflow, bin/release.sh and phpxe updates are written once, and the manifest readied', function () use ($tmp) {
    $root = "$tmp/rel-app";
    mkdir($root, 0777, true);
    file_put_contents("$root/phpxe-desktop.json", json_encode(['id' => 'com.example.rel', 'name' => 'Rel', 'version' => '0.1.0', 'php' => ['extensions' => ['sodium', 'mbstring']], 'build' => ['mode' => 'bundled', 'exclude' => ['*.md']], 'window' => new stdClass()], JSON_PRETTY_PRINT));
    file_put_contents("$root/composer.json", json_encode(['scripts' => ['build' => 'x', 'test' => 'php tests/run.php']]));
    same(['.github/workflows/release.yml', 'bin/release.sh', '.github/workflows/phpxe-update.yml'], Projects::ReleaseFilesMissing($root));
    $done = Projects::AddReleaseFiles($root);
    same([], Projects::ReleaseFilesMissing($root));
    same(file_get_contents(dirname(__DIR__) . '/templates/release/release.yml'), file_get_contents("$root/.github/workflows/release.yml"), 'the workflow as it is');
    same(file_get_contents(dirname(__DIR__) . '/templates/release/release.sh'), file_get_contents("$root/bin/release.sh"));
    check(Places::Runs("$root/bin/release.sh"), 'bin/release.sh runs');
    $update = file_get_contents("$root/.github/workflows/phpxe-update.yml");
    check(str_contains($update, 'extensions: sodium, mbstring'), 'the manifest\'s extensions');
    check(str_contains($update, 'test: composer test'), 'composer.json has a test script');
    check(str_contains($update, 'schedule:') && str_contains($update, 'repository_dispatch:'), 'runs on a schedule as well as on phpxe\'s notice');
    check(!str_contains($update, '__'), 'every blank filled in');
    $m = json_decode(file_get_contents("$root/phpxe-desktop.json"), true);
    same('pack', $m['build']['protect']);
    same(['*.md', 'bin/release.sh', 'dist/'], $m['build']['exclude']);
    same('bundled', $m['build']['mode'], 'the rest stays');
    check(str_contains(file_get_contents("$root/phpxe-desktop.json"), '"window": {}'), 'an empty {} stays an object');
    check(in_array('Wrote bin/release.sh.', $done, true) && in_array('build.protect is "pack" now: releases carry their code packed.', $done, true), implode(' ', $done));
    // Again: nothing overwritten, nothing changed.
    file_put_contents("$root/bin/release.sh", "#!/bin/sh\necho mine\n");
    $again = Projects::AddReleaseFiles($root);
    same("#!/bin/sh\necho mine\n", file_get_contents("$root/bin/release.sh"), 'a file there already is kept');
    same($m, json_decode(file_get_contents("$root/phpxe-desktop.json"), true));
    same(3, count(array_filter($again, fn($d) => str_contains($d, 'was there already'))), implode(' ', $again));
    // A protect of its own is left, with a word; no extensions and no test script = the shared workflow's default and composer build.
    $other = "$tmp/rel-none";
    mkdir($other, 0777, true);
    file_put_contents("$other/phpxe-desktop.json", json_encode(['id' => 'com.example.none', 'name' => 'None', 'build' => ['protect' => 'strip']]));
    $done = Projects::AddReleaseFiles($other);
    same('strip', json_decode(file_get_contents("$other/phpxe-desktop.json"), true)['build']['protect']);
    check((bool)array_filter($done, fn($d) => str_contains($d, 'stays "strip"')), implode(' ', $done));
    $update = file_get_contents("$other/.github/workflows/phpxe-update.yml");
    check(str_contains($update, 'extensions: ' . Projects::UPDATE_EXTENSIONS) && str_contains($update, 'test: composer build'), $update);
    check((bool)array_filter($done, fn($d) => str_contains($d, 'no "test" script')), implode(' ', $done));
    throws(fn() => Projects::AddReleaseFiles("$tmp/nowhere"), 'desktop app');
    // New desktop apps get them as the job's last step; sites don't.
    $steps = Projects::NewSteps('hello', "$tmp/new-hello", 'Hello', 'com.example.hello', '/x/pd');
    same(2, count($steps));
    same("$tmp/new-hello", end($steps[1]['argv']));
    check(str_ends_with($steps[1]['argv'][count($steps[1]['argv']) - 2], 'bin/release-files.php'), implode(' ', $steps[1]['argv']));
    $xp = Projects::NewSteps('xepress', "$tmp/new-xp", 'Xp', 'com.example.xp', null);
    same('Release files: the GitHub workflow, bin/release.sh, phpxe updates', end($xp)['label'], 'an xepress app too, after composer install');
    check(!array_filter(Projects::NewSteps('site', "$tmp/new-site2", 'Site', '', null), fn($s) => str_contains($s['label'], 'Release files')), 'not for a site');
});

test('phpxe and phpxe-desktop checkouts are projects of their own, with their own tasks', function () use ($tmp) {
    $phpxe = "$tmp/src/phpxe";
    @mkdir("$phpxe/packages", 0777, true);
    file_put_contents("$phpxe/composer.json", json_encode(['name' => 'acidtumbleweed/phpxe', 'description' => 'Components.', 'type' => 'library']));
    $p = Projects::Inspect($phpxe);
    same(['phpxe', true, '', false, null], [$p['kind'], $p['source'], $p['version'], $p['installed'], $p['built']]);
    same(['test'], array_keys(Projects::SourceTasks($p)));
    same(['composer', 'test'], Projects::SourceTasks($p)['test']['steps'][0]['argv']);

    $desk = "$tmp/src/phpxe-desktop";
    @mkdir("$desk/launcher/target/release", 0777, true);
    file_put_contents("$desk/composer.json", json_encode(['name' => 'acidtumbleweed/phpxe-desktop']));
    file_put_contents("$desk/launcher/Cargo.toml", "[package]\nname = \"phpxe-desktop\"\nversion = \"0.5.0\"\n\n[dependencies]\nserde = { version = \"1\" }\n");
    $d = Projects::Inspect($desk);
    same(['phpxe-desktop', '0.5.0', true, null], [$d['kind'], $d['version'], $d['installed'], $d['built']]);
    file_put_contents("$desk/launcher/target/release/phpxe-desktop", 'x');
    same('launcher/target/release/phpxe-desktop', Projects::Inspect($desk)['built']['name']);
    $tasks = Projects::SourceTasks($d);
    same(['test', 'build', 'e2e', 'install'], array_keys($tasks));
    same(["$desk/launcher/target/release/phpxe-desktop", 'setup'], $tasks['install']['steps'][1]['argv'], 'the build installs itself');
    same("$desk/launcher", $tasks['build']['steps'][0]['cwd']);

    // Anything else without a phpxe-desktop.json still isn't a project.
    @mkdir("$tmp/src/other", 0777, true);
    file_put_contents("$tmp/src/other/composer.json", json_encode(['name' => 'someone/library']));
    same(null, Projects::Inspect("$tmp/src/other"));
    @mkdir("$tmp/src/fake", 0777, true);
    file_put_contents("$tmp/src/fake/composer.json", json_encode(['name' => 'acidtumbleweed/phpxe-desktop']));
    same(null, Projects::Inspect("$tmp/src/fake"), 'no launcher: not phpxe-desktop\'s checkout');
    same(false, Projects::Inspect("$tmp/cli")['source'], 'apps aren\'t sources');
});

test('phpxe sites: found by composer.json or phpxe.json, served by PHP\'s own server, made from the template', function () use ($tmp) {
    $site = "$tmp/sites/blog";
    @mkdir("$site/public", 0777, true);
    file_put_contents("$site/composer.json", json_encode(['name' => 'local/blog', 'require' => ['acidtumbleweed/phpxe' => 'dev-main']]));
    file_put_contents("$site/public/index.php", '<?php');
    file_put_contents("$site/phpxe.json", '{}');
    @mkdir("$site/pages", 0777, true);
    $p = Projects::Inspect($site);
    same(['site', true, 'public', 'public/index.php', 'blog'], [$p['kind'], $p['site'], $p['docroot'], $p['router'], $p['name']]);
    $port = Projects::SitePort($site);
    check($port >= 8100 && $port < 8900 && $port === Projects::SitePort($site), 'a stable port of its own');
    same(9000, Projects::SitePort($site, ['port' => 9000]));
    $argv = Projects::SiteArgv($p, 9000);
    same(['-S', '127.0.0.1:9000', '-t', 'public', 'public/index.php'], array_slice($argv, -5));
    same(['vendor/bin/phpxe', 'build', 'pages', 'build', '--config=phpxe.json', '--format=php'], Projects::BuildCommands($p)[0], 'no build script: phpxe itself');

    // A plain folder with only phpxe.json is a site too; one without either isn't.
    @mkdir("$tmp/sites/plain", 0777, true);
    file_put_contents("$tmp/sites/plain/phpxe.json", '{}');
    same(['site', '.', null], [Projects::Inspect("$tmp/sites/plain")['kind'], Projects::Inspect("$tmp/sites/plain")['docroot'], Projects::Inspect("$tmp/sites/plain")['router']]);
    @mkdir("$tmp/sites/none", 0777, true);
    file_put_contents("$tmp/sites/none/composer.json", json_encode(['name' => 'x/y', 'require' => ['php' => '>=8.2']]));
    same(null, Projects::Inspect("$tmp/sites/none"));

    // The port is checked.
    $store = new Store("$tmp/store-sites.sqlite");
    throws(fn() => Projects::SaveOptions($store, $p, ['run' => ['port' => 80]]), '1024 to 65535');
    throws(fn() => Projects::SaveOptions($store, $p, ['run' => ['port' => 70000]]), '1024 to 65535');
    same(8123, Projects::SaveOptions($store, $p, ['run' => ['port' => '8123']])['run']['port']);

    // The template: templates/site.json is templates/site/ (bin/site-template.php), names escaped per file.
    $files = Projects::SiteFiles('Ann\'s <b>{x}</b> & Co');
    $dir = dirname(__DIR__) . '/templates/site';
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    $want = [];
    foreach ($it as $f)
        $want[] = substr($f->getPathname(), strlen($dir) + 1);
    sort($want);
    $got = array_keys($files);
    sort($got);
    same($want, $got, 'site.json is out of date: php bin/site-template.php');
    check(str_contains($files['components/layout.html'], 'Ann&#039;s &lt;b&gt;&#123;x}&lt;/b&gt; &amp; Co'), 'escaped in HTML, { too');
    same('local/ann-s-b-x-b-co', json_decode($files['composer.json'], true)['name'] ?? null);
    same('Ann\'s <b>{x}</b> & Co: a website made with phpxe.', json_decode($files['composer.json'], true)['description']);
    same('Ann\'s <b>{x}</b> & Co', json_decode($files['composer.json'], true)['extra']['name']);
    check(!str_contains(implode('', $files), '__NAME__') && !str_contains(implode('', $files), '__SLUG__'));

    if (Proc::Which('composer') !== null)
    {
        $steps = Projects::NewSteps('site', "$tmp/sites/new", 'My site', '', null);
        same(['composer', 'install', '--no-progress'], $steps[count($steps) - 2]['argv']);
        same(['composer', 'build'], $steps[count($steps) - 1]['argv']);
        same("$tmp/sites/new/composer.json", array_values(array_filter($steps, fn($s) => isset($s['write']) && str_ends_with($s['write']['path'], 'composer.json')))[0]['write']['path']);
        throws(fn() => Projects::NewSteps('site', "$tmp/sites/new", 'Bad "name"', '', null), 'no quotes');
    }

    // Also a desktop app: a manifest from its docroot and front controller.
    throws(fn() => Projects::MakeDesktop($site, 'Blog', 'not an id'), 'reverse-DNS');
    Projects::MakeDesktop($site, 'Blog', 'com.example.blog');
    $m = json_decode(file_get_contents("$site/phpxe-desktop.json"), true);
    same(['com.example.blog', 'public', 'public/index.php'], [$m['id'], $m['docroot'], $m['entry']]);
    same(['vendor/bin/phpxe build pages build --config=phpxe.json --format=php'], $m['build']['before']);
    same('app', Projects::Inspect($site)['kind'], 'now it\'s an app');
    throws(fn() => Projects::MakeDesktop($site, 'Blog', 'com.example.blog'), 'already');
    throws(fn() => Projects::MakeDesktop("$tmp/sites/none", 'X', 'com.example.x'), 'no phpxe-desktop.json');
});

test('apps that are also websites (phpxe-web.json): the web side, its server, its setup once, words filled in, problems said', function () use ($tmp) {
    $app = "$tmp/hybrid";
    @mkdir("$app/web/public", 0777, true);
    @mkdir("$app/public", 0777, true);
    @mkdir("$app/vendor", 0777, true);
    @mkdir("$app/.git", 0777, true);
    file_put_contents("$app/.gitignore", "/vendor/\n");
    file_put_contents("$app/phpxe-desktop.json", json_encode(['id' => 'com.example.hybrid', 'name' => 'Hybrid', 'version' => '1.0.0', 'dev' => ['run' => ['vendor/bin/phpxe build pages build']]]));
    file_put_contents("$app/web/public/index.php", '<?php');
    file_put_contents("$app/phpxe-web.json", json_encode([
        'docroot' => 'web/public', 'start' => '/',
        'php' => ['version' => '>=8.2', 'extensions' => ['sodium'], 'ini' => ['memory_limit' => '256M']],
        'env' => ['MY_CONFIG' => '{local}/config.php', 'MY_PORT' => '{port}'],
        'setup' => ['run' => ['php bin/setup --data={local}/data', 'touch "{local}/config.php"'], 'makes' => '{local}/config.php'],
        'commands' => ['Invite code' => 'php bin/admin invite', ' Accounts ' => 'bin/admin accounts --data={local}/data'],
    ]));
    $p = Projects::Inspect($app);
    same('app', $p['kind'], 'still a desktop app');
    $w = $p['web'];
    same(null, $w['problem']);
    same(['web/public', 'web/public/index.php', '/', '>=8.2', ['sodium'], ['memory_limit' => '256M'], true, null],
        [$w['docroot'], $w['entry'], $w['start'], $w['version'], $w['extensions'], $w['ini'], $w['local'], $w['build']], 'the entry is docroot/index.php when it is there');
    $port = Projects::SitePort($app);
    same("http://127.0.0.1:$port/", Projects::WebUrl($p, $port));
    same(['-d', 'memory_limit=256M', '-S', '127.0.0.1:9100', '-t', 'web/public', 'web/public/index.php'], array_slice(Projects::WebArgv($p, 9100), -7));
    $env = Projects::WebEnv($p, 9100);
    same(["$app/.phpxe-web/config.php", '9100', '4'], [$env['MY_CONFIG'], $env['MY_PORT'], $env['PHP_CLI_SERVER_WORKERS']]);
    same([['vendor/bin/phpxe', 'build', 'pages', 'build']], Projects::WebBuildCommands($p), 'the build is the app\'s dev.run unless the file says otherwise');
    // The web side's own commands: by label (trimmed), each a step like a setup command.
    same(['Invite code' => 'php bin/admin invite', 'Accounts' => 'bin/admin accounts --data={local}/data'], $w['commands']);
    $step = Projects::WebCommandStep($p, 9100, 'Invite code');
    same([[Proc::AppPhp()[0], 'bin/admin', 'invite'], 'Invite code: php bin/admin invite', $app], [$step['argv'], $step['label'], $step['cwd']]);
    same([['bin/admin', 'accounts', "--data=$app/.phpxe-web/data"], 'Accounts: bin/admin accounts --data=.phpxe-web/data'], [Projects::WebCommandStep($p, 9100, 'Accounts')['argv'], Projects::WebCommandStep($p, 9100, 'Accounts')['label']]);
    throws(fn() => Projects::WebCommandStep($p, 9100, 'Nope'), 'no command "Nope"');

    // Setup: steps until what they make is there; the {local} folder made and kept out of Git (one line, once).
    $steps = Projects::WebSetupSteps($p, 9100);
    same(2, count($steps));
    same([Proc::AppPhp()[0], 'bin/setup', "--data=$app/.phpxe-web/data"], $steps[0]['argv'], 'php = the php on PATH, words filled in');
    same(['Set up: php bin/setup --data=.phpxe-web/data', $app], [$steps[0]['label'], $steps[0]['cwd']]);
    same(['touch', "$app/.phpxe-web/config.php"], $steps[1]['argv']);
    check(is_dir("$app/.phpxe-web"), 'the local folder is made');
    same("/vendor/\n/.phpxe-web/\n", file_get_contents("$app/.gitignore"));
    touch("$app/.phpxe-web/config.php");
    same([], Projects::WebSetupSteps($p, 9100), 'nothing once the config is there');
    same("/vendor/\n/.phpxe-web/\n", file_get_contents("$app/.gitignore"), 'the ignore line once');

    // Problems are said (the page shows them, Serve refuses), never thrown: the app still shows.
    $problem = function (string $json) use ($app): string {
        file_put_contents("$app/phpxe-web.json", $json);
        $p = Projects::Inspect($app);
        same('app', $p['kind']);
        return (string)$p['web']['problem'];
    };
    check(str_contains($problem('{"docroot": "nowhere"}'), "nowhere/ isn't there"));
    check(str_contains($problem('{"commands": ["php x"]}'), 'object of labelled commands'));
    check(str_contains($problem('{"commands": {"": "php x"}}'), 'label is a few words'));
    check(str_contains($problem('{"commands": {"Do": ""}}'), 'command "Do" is text'));
    check(str_contains($problem('{"commands": {' . implode(',', array_map(fn($i) => "\"c$i\": \"x\"", range(1, 13))) . '}}'), 'at most 12'));
    same([], Projects::InspectWeb($app)['commands'] ?? null, 'none by default');
    check(str_contains($problem('{"entry": "../x.php"}'), 'inside the app'));
    check(str_contains($problem('{"entry": "/etc/passwd"}'), 'inside the app'));
    check(str_contains($problem('{"setup": {"run": ["x"], "makes": "{home}/../x"}}'), 'inside the app'));
    check(str_contains($problem('{"env": {"PATH": "/x"}}'), 'env is'));
    check(str_contains($problem('{"env": {"PHPXE_DESKTOP": "1"}}'), 'env is'));
    check(str_contains($problem('{"env": {"lower": "1"}}'), 'env is'));
    check(str_contains($problem('{"start": "nope"}'), 'start is a path'));
    check(str_contains($problem('{"php": {"ini": {"memory_limit": "a b"}}}'), 'php.ini is'));
    check(str_contains($problem('{"setup": {"makes": "x"}}'), 'setup is'));
    check(str_contains($problem('{"deploy": {}}'), "doesn't know"));
    check(str_contains($problem('nope'), 'valid JSON'));
    same('', $problem('{}'), 'nothing to say about an empty file');

    // {} = public/ in a browser: no entry without an index.php there; "build": [] = no build step; no {local}.
    file_put_contents("$app/phpxe-web.json", '{"build": []}');
    $p = Projects::Inspect($app);
    same(['public', null, [], false, []], [$p['web']['docroot'], $p['web']['entry'], Projects::WebBuildCommands($p), $p['web']['local'], Projects::WebSetupSteps($p, 9100)]);
    same('http://127.0.0.1:9100/', Projects::WebUrl($p, 9100));

    // No file, no web side; a site has none either.
    @mkdir("$tmp/hybrid-none/public", 0777, true);
    file_put_contents("$tmp/hybrid-none/phpxe-desktop.json", json_encode(['id' => 'com.example.none', 'name' => 'None']));
    same(null, Projects::Inspect("$tmp/hybrid-none")['web']);
    @mkdir("$tmp/hybrid-site", 0777, true);
    file_put_contents("$tmp/hybrid-site/phpxe.json", '{}');
    same(null, Projects::Inspect("$tmp/hybrid-site")['web']);
});

test('Adding packages and cloning repositories: names, constraints, addresses and folders are checked', function () use ($tmp) {
    same(['monolog/monolog', ''], Projects::PackageArg('Monolog/Monolog'));
    same(['acidtumbleweed/phpxe-bulma', '^1.2 || dev-main'], Projects::PackageArg('acidtumbleweed/phpxe-bulma:^1.2 || dev-main'));
    throws(fn() => Projects::PackageArg('--dev'), 'package name');
    throws(fn() => Projects::PackageArg('monolog'), 'package name');
    throws(fn() => Projects::PackageArg('a/b:$(rm -rf /)'), 'version constraint');
    same('https://github.com/acidtumbleweed/phpxe.git', Projects::RepoUrl('acidtumbleweed/phpxe'));
    same('https://gitlab.com/x/y.git', Projects::RepoUrl('https://gitlab.com/x/y.git'));
    foreach (['ext::sh -c touch% /tmp/x', '/etc', 'git@github.com:a/b.git', 'http://example.com/a', 'https://h/../a', '-u/x'] as $bad)
        throws(fn() => Projects::RepoUrl($bad), 'repository to clone');
    @mkdir("$tmp/lib-app/lib", 0777, true);
    $steps = Projects::CloneIntoSteps("$tmp/lib-app", 'a/b', 'lib/parser', 'v1.0');
    same(['git', 'clone', '--depth', '1', '--branch', 'v1.0', '--', 'https://github.com/a/b.git', realpath("$tmp/lib-app") . '/lib/parser'], $steps[0]['argv']);
    throws(fn() => Projects::CloneIntoSteps("$tmp/lib-app", 'a/b', 'lib'), 'already there');
    throws(fn() => Projects::CloneIntoSteps("$tmp/lib-app", 'a/b', '../out'), 'inside the app');
    throws(fn() => Projects::CloneIntoSteps("$tmp/lib-app", 'a/b', 'x', '--upload-pack=sh'), 'branch or tag');
    throws(fn() => Projects::RequireSteps(['path' => "$tmp/lib-app", 'name' => 'Lib'], 'a/b', false), 'no composer.json');
    file_put_contents("$tmp/lib-app/composer.json", '{}');
    if (Proc::Which('composer') !== null)
        same(['composer', 'require', '--dev', '--no-progress', '--', 'a/b:^2'], Projects::RequireSteps(['path' => "$tmp/lib-app", 'name' => 'Lib'], 'a/b:^2', true)[0]['argv']);
});

test('The xepress website template clones xepress, keeps it as upstream and installs (no manifest)', function () use ($tmp) {
    if (Proc::Which('git') === null || Proc::Which('composer') === null)
        return;
    $steps = Projects::NewSteps('xepress-site', "$tmp/xp-site", 'My Website', '', null);
    same(['Fetch xepress', 'Keep xepress as "upstream"', 'composer install'], array_column($steps, 'label'));
    same(['git', 'remote', 'rename', 'origin', 'upstream'], $steps[1]['argv']);
    $app = Projects::NewSteps('xepress', "$tmp/xp-app", 'My App', 'com.example.xp', null);
    check(str_ends_with($app[1]['write']['path'], 'phpxe-desktop.json'), 'the desktop template still writes a manifest');
});

test('Options are checked and saved (and can go into the manifest)', function () use ($tmp) {
    $store = new Store("$tmp/store.sqlite");
    file_put_contents("$tmp/app/phpxe-desktop.json", json_encode(['id' => 'com.example.app', 'name' => 'App']));
    $project = ['path' => "$tmp/app"];
    throws(fn() => Projects::SaveOptions($store, $project, ['build' => ['out' => '../../etc/x']]), 'plain path');
    throws(fn() => Projects::SaveOptions($store, $project, ['build' => ['mode' => 'weird']]));
    throws(fn() => Projects::SaveOptions($store, $project, ['build' => ['runtime' => 'bad name;rm']]));
    throws(fn() => Projects::SaveOptions($store, $project, ['build' => ['protect' => 'obfuscate']]), 'none, strip or pack');
    Projects::SaveOptions($store, $project, ['run' => ['args' => '-v'], 'build' => ['mode' => 'bundled', 'runtime' => 'php-8.3-static', 'out' => 'dist/app-x', 'protect' => 'pack', 'sign' => true], 'saveToManifest' => true]);
    $o = Projects::Options($store, "$tmp/app");
    same('-v', $o['run']['args']);
    same('dist/app-x', $o['build']['out']);
    $m = json_decode(file_get_contents("$tmp/app/phpxe-desktop.json"), true);
    same(['mode' => 'bundled', 'runtime' => 'php-8.3-static', 'protect' => 'pack'], $m['build']);
    same(true, $o['build']['sign']);
    same('window', $o['run']['show'], 'a served site shows in a preview window by default');
    Projects::SaveOptions($store, $project, ['run' => ['show' => 'browser']]);
    same('browser', Projects::Options($store, "$tmp/app")['run']['show']);
    throws(fn() => Projects::SaveOptions($store, $project, ['run' => ['show' => 'tv']]), 'in a window');
});

test('Signing: the key file, its public half, and which phpxe-desktop can sign', function () use ($tmp) {
    putenv("XDG_CONFIG_HOME=$tmp/config");
    same("$tmp/config/phpxe-desktop/signing.key", Signing::KeyFile());
    same(['key' => Signing::KeyFile(), 'exists' => false, 'public' => null], Signing::Info());
    @mkdir("$tmp/config/phpxe-desktop", 0700, true);
    file_put_contents(Signing::KeyFile(), str_repeat('ab', 32) . "\n");
    file_put_contents("$tmp/config/phpxe-desktop/signing.pub", str_repeat('cd', 32) . "\n");
    same(str_repeat('cd', 32), Signing::Info()['public']);
    throws(fn() => Signing::Make('/bin/false'), 'already have');
    same(false, Signing::Supported('0.2.1'));
    same(true, Signing::Supported('0.3.0'));
    same(false, Signing::Supported(null));
    putenv('XDG_CONFIG_HOME');
});

// endregion

// region jobs and terminals

test('A job runs its steps and records how it ended', function () use ($tmp) {
    $jobs = new Jobs("$tmp/jobs");
    $id = $jobs->Start('Test', [
        ['label' => 'say hi', 'argv' => ['echo', 'hi']],
        ['label' => 'write', 'write' => ['path' => "$tmp/written.txt", 'content' => 'ok']],
    ]);
    for ($i = 0; $i < 100 && $jobs->Get($id)['state'] === 'running'; $i++)
        usleep(50000);
    $job = $jobs->Get($id);
    same('ok', $job['state']);
    check(str_contains($job['log'], 'hi'), 'no output');
    same('ok', file_get_contents("$tmp/written.txt"));

    // A new site's steps write into folders nothing made yet (pages/, public/): the write step makes them.
    $site = "$tmp/new-site";
    $steps = array_values(array_filter(Projects::NewSteps('site', $site, 'My Site', '', null), fn($s) => isset($s['write'])));
    $id = $jobs->Start('New site', $steps);
    for ($i = 0; $i < 100 && $jobs->Get($id)['state'] === 'running'; $i++)
        usleep(50000);
    same('ok', $jobs->Get($id)['state'], $jobs->Get($id)['log']);
    check(is_file("$site/pages/index.html") && is_file("$site/public/index.php") && is_file("$site/components/layout.html"), 'the template\'s files');

    $id = $jobs->Start('Fails', [['label' => 'false', 'argv' => ['false']], ['label' => 'never', 'argv' => ['echo', 'never']]]);
    for ($i = 0; $i < 100 && $jobs->Get($id)['state'] === 'running'; $i++)
        usleep(50000);
    same('failed', $jobs->Get($id)['state']);
    check(!str_contains($jobs->Get($id)['log'], "\nnever"), 'it went on after a failure');
});

test('A terminal on Windows: the shell under phpxe-desktop pty, alive by its heartbeat', function () use ($tmp) {
    $spec = ['pty' => 'C:/x/phpxe-desktop.exe', 'shell' => 'C:\\Windows\\System32\\WindowsPowerShell\\v1.0\\powershell.exe', 'cols' => 90, 'rows' => 20];
    same(['C:/x/phpxe-desktop.exe', 'pty', '--cols', '90', '--rows', '20', '--size', 'T/t1.size', '--out', 'T/t1.out', '--', $spec['shell'], '-NoLogo'], Terminals::PtyCommand($spec, 'T/t1'));
    same(['cmd.exe'], array_slice(Terminals::PtyCommand(['shell' => 'cmd.exe'] + $spec, 'T/t1'), 11), 'the command prompt takes no PowerShell options');
    @mkdir("$tmp/beat");
    check(!Terminals::Living("$tmp/beat/t1", 123, true), 'no heartbeat: not alive');
    touch("$tmp/beat/t1.beat");
    check(Terminals::Living("$tmp/beat/t1", 0, true));
    touch("$tmp/beat/t1.beat", time() - 30);
    check(!Terminals::Living("$tmp/beat/t1", 0, true), 'a stale heartbeat: its keeper is gone');
});

test('A terminal is a real shell with a size', function () use ($tmp) {
    if (PHP_OS_FAMILY === 'Windows')
        return;   // bash and tput: the Windows terminal is PowerShell under phpxe-desktop pty
    $terms = new Terminals("$tmp/terms");
    $t = $terms->Start("$tmp/app", 'bash', "$tmp/app", 90, 20);
    try
    {
        usleep(300000);
        $terms->Write($t['id'], "pwd; tput cols; echo done-\$((40+2))\r");
        $out = '';
        $next = 0;
        for ($i = 0; $i < 40 && !str_contains($out, 'done-42'); $i++)
        {
            $r = $terms->Read($t['id'], $next, 0.25);
            $out .= $r['data'];
            $next = $r['next'];
        }
        check(str_contains($out, 'done-42'), "no answer: $out");
        check(str_contains($out, "$tmp/app"), 'it didn\'t start in the app\'s folder');
        check((bool)preg_match('~\b90\b~', $out), 'the size wasn\'t set');
        same(1, count($terms->List("$tmp/app")));
        same(0, count($terms->List('')));
    }
    finally
    {
        $terms->Close($t['id']);
    }
    same(null, $terms->Info($t['id']));
});

// endregion

// region git

test('Git: start a repository, commit, branch, diff, discard', function () use ($tmp) {
    $root = "$tmp/repo";
    mkdir("$root/pages", 0777, true);
    file_put_contents("$root/pages/index.html", "<h1>One</h1>\n");
    same(false, Git::IsRepo($root));
    Git::Init($root);
    check(Git::IsRepo($root));
    throws(fn() => Git::Commit($root, 'First', null), 'who you are');
    Git::SetIdentity($root, 'Test Person', 'test@example.com');
    same(['name' => 'Test Person', 'email' => 'test@example.com'], Git::Identity($root));
    check(str_contains(Git::Diff($root, 'pages/index.html'), '+<h1>One</h1>'), 'a new file\'s diff');
    throws(fn() => Git::Commit($root, '  ', null), 'message');
    Git::Commit($root, 'First', null);
    $s = Git::Status($root);
    same('main', $s['branch']);
    same([], $s['files']);

    file_put_contents("$root/pages/index.html", "<h1>Two</h1>\n");
    file_put_contents("$root/pages/new.html", "new\n");
    $s = Git::Status($root);
    $states = array_column($s['files'], 'state', 'path');
    same('changed', $states['pages/index.html'] ?? null);
    same('new', $states['pages/new.html'] ?? null);
    check(str_contains(Git::Diff($root, 'pages/index.html'), '+<h1>Two</h1>'));

    Git::Commit($root, 'Only the new page', ['pages/new.html']);
    same(['pages/index.html'], array_column(Git::Status($root)['files'], 'path'), 'only the ticked file is committed');
    throws(fn() => Git::Commit($root, 'x', ['../outside']));
    throws(fn() => Git::Commit($root, 'x', ['--all']));

    Git::Discard($root, 'pages/index.html');
    same("<h1>One</h1>\n", file_get_contents("$root/pages/index.html"));

    // Everything at once: tracked changes back to the last commit (staged ones too), new files only when asked, ignored
    // files never.
    file_put_contents("$root/.gitignore", "scratch/\n");
    Git::Commit($root, 'Ignore scratch', ['.gitignore']);
    file_put_contents("$root/pages/index.html", "<h1>Three</h1>\n");
    file_put_contents("$root/pages/extra.html", "extra\n");
    Git::Run($root, ['add', '--', 'pages/extra.html']);
    file_put_contents("$root/pages/another.html", "another\n");
    file_put_contents("$root/pages/gone.html", "gone\n");
    mkdir("$root/scratch");
    file_put_contents("$root/scratch/note.txt", "kept\n");
    // ↶ never touches a file that's in no commit, staged or not; a delete is asked for by name.
    throws(fn() => Git::Discard($root, 'pages/extra.html'), 'new file');
    check(is_file("$root/pages/extra.html"), 'a staged new file survives a refused discard');
    Git::Discard($root, 'pages/gone.html', true);
    check(!is_file("$root/pages/gone.html"), 'deleted when asked');
    throws(fn() => Git::Discard($root, '../outside', true));
    $said = Git::DiscardAll($root, false);
    same("<h1>One</h1>\n", file_get_contents("$root/pages/index.html"));
    check(is_file("$root/pages/extra.html") && is_file("$root/pages/another.html"), 'new files stay unless asked: ' . $said);
    same(['pages/another.html' => 'new', 'pages/extra.html' => 'new'], array_column(Git::Status($root)['files'], 'state', 'path'), 'a staged new file is a new file again');
    same('Threw away the changes to 1 file and kept 2 new files.', $said);
    // A conflict ends too: the file is as the last commit left it.
    Git::Switch($root, 'side', true);
    file_put_contents("$root/pages/index.html", "<h1>Side</h1>\n");
    Git::Commit($root, 'Side', null);
    Git::Switch($root, 'main');
    file_put_contents("$root/pages/index.html", "<h1>Main</h1>\n");
    Git::Commit($root, 'Main', ['pages/index.html']);
    same(1, Git::Run($root, ['merge', 'side'])['code'], 'a conflict');
    same('conflict', array_column(Git::Status($root)['files'], 'state', 'path')['pages/index.html'] ?? null);
    $said = Git::DiscardAll($root, false);
    same("<h1>Main</h1>\n", file_get_contents("$root/pages/index.html"));
    same([], array_filter(Git::Status($root)['files'], fn($f) => $f['state'] !== 'new'), 'the merge is off: ' . $said);
    Git::DeleteBranch($root, 'side', true);
    same('Deleted 2 new files.', Git::DiscardAll($root, true));
    check(!is_file("$root/pages/extra.html") && !is_file("$root/pages/another.html"), 'new files deleted when asked');
    check(is_file("$root/scratch/note.txt"), 'ignored files are never touched');
    same([], Git::Status($root)['files']);
    check(str_starts_with(Git::DiscardAll($root, true), 'Nothing to throw away'));

    Git::Switch($root, 'feature', true);
    same('feature', Git::Status($root)['branch']);
    throws(fn() => Git::Switch($root, 'bad..name', true));
    Git::Switch($root, 'main');
    Git::DeleteBranch($root, 'feature');
    same(['main'], array_column(Git::Branches($root), 'name'));
    same(['Main', 'Ignore scratch', 'Only the new page', 'First'], array_column(Git::Log($root), 'subject'));
});

test('Git: push steps set up the upstream the first time', function () use ($tmp) {
    $root = "$tmp/repo";
    $bare = "$tmp/remote.git";
    exec('git init -q --bare ' . escapeshellarg($bare));
    Git::Run($root, ['remote', 'add', 'origin', $bare]);
    $steps = Git::PushSteps($root);
    check(in_array('--set-upstream', $steps[0]['argv'], true), json_encode($steps));
    $jobs = new Jobs("$tmp/jobs");
    $id = $jobs->Start('Push', $steps, [], Git::ENV);
    for ($i = 0; $i < 100 && $jobs->Get($id)['state'] === 'running'; $i++)
        usleep(50000);
    same('ok', $jobs->Get($id)['state'], $jobs->Get($id)['log']);
    $s = Git::Status($root);
    same('origin/main', $s['upstream']);
    same(0, $s['ahead']);
});

test('Git: every app\'s state against its remote; Fetch all and Pull all go on past one that fails', function () use ($tmp) {
    $root = "$tmp/repo";                       // the earlier test's repository, pushed to $tmp/remote.git
    $other = "$tmp/other";
    exec('git clone -q -b main ' . escapeshellarg("$tmp/remote.git") . ' ' . escapeshellarg($other));
    same('current', Git::Sync($root)['state']);
    same('current', Git::Sync($other)['state']);
    same(['state' => 'none'], Git::Sync("$tmp/jobs"));
    same([null, null], [Git::Sync($other)['tag'], Git::Sync($other)['unreleased']], 'no tag: never released');
    exec('git -C ' . escapeshellarg($other) . ' tag v0.1.0');
    same(['v0.1.0', 0], [Git::Sync($other)['tag'], Git::Sync($other)['unreleased']], 'released');
    exec('git -C ' . escapeshellarg($other) . ' commit -q --allow-empty -m after');
    same(1, Git::Sync($other)['unreleased'], 'a commit since the release');
    exec('git -C ' . escapeshellarg($other) . ' reset -q --hard HEAD~1 && git -C ' . escapeshellarg($other) . ' tag -d v0.1.0');

    // A new commit pushed from the other clone: $root only knows after a fetch.
    file_put_contents("$other/more.txt", "more\n");
    Git::Commit($other, 'More', null);
    Git::Run($other, ['push', '-q']);
    $local = "$tmp/local";
    mkdir($local);
    Git::Init($local);                           // no remote: left out of both
    $broken = "$tmp/broken";
    exec('git clone -q -b main ' . escapeshellarg("$tmp/remote.git") . ' ' . escapeshellarg($broken));
    Git::Run($broken, ['remote', 'set-url', 'origin', "$tmp/gone.git"]);
    $apps = [$broken => 'Broken', $root => 'Repo', $local => 'Local', "$tmp/jobs" => 'Not git'];
    same('local', Git::Sync($local)['state']);

    $run = function (array $steps) use ($tmp) {
        $jobs = new Jobs("$tmp/jobs-all");
        $id = $jobs->Start('All', $steps, ['kind' => 'git-all'], Git::ENV);
        for ($i = 0; $i < 200 && $jobs->Get($id)['state'] === 'running'; $i++)
            usleep(50000);
        return $jobs->Get($id);
    };
    $steps = Git::FetchAllSteps($apps);
    same(['git fetch: Broken', 'git fetch: Repo'], array_column($steps, 'label'));
    $job = $run($steps);
    same('failed', $job['state'], 'one failed, so the job did');
    check(str_contains($job['log'], 'git fetch: Repo') && str_contains($job['log'], "1 of 2 didn't work"), $job['log']);
    $s = Git::Sync($root);
    same('behind', $s['state'], 'the other one was still fetched');
    same(1, $s['behind']);
    check($s['fetched'] !== null);

    file_put_contents("$root/mine.txt", "mine\n");
    check(Git::Sync($root)['changed'], 'changed files show');
    $job = $run(Git::PullAllSteps([$root => 'Repo', $local => 'Local']));
    same('ok', $job['state'], $job['log']);
    $s = Git::Sync($root);
    same('current', $s['state']);
    check(is_file("$root/more.txt"), 'pulled');

    // One with a commit of its own and one to pull: not merged by Pull all.
    Git::Commit($root, 'Mine', ['mine.txt']);
    file_put_contents("$other/again.txt", "again\n");
    Git::Commit($other, 'Again', null);
    Git::Run($other, ['push', '-q']);
    Git::Run($root, ['fetch', '-q']);
    same('diverged', Git::Sync($root)['state']);
    $job = $run(Git::PullAllSteps([$root => 'Repo']));
    same('failed', $job['state']);
    same('diverged', Git::Sync($root)['state'], 'no merge made');
    Git::Run($root, ['reset', '-q', '--hard', 'origin/main']);
});

test('Proc::RunMany runs programs together and keeps their order', function () {
    $r = Proc::RunMany([[PHP_BINARY, '-r', 'usleep(200000); echo "slow";'], [PHP_BINARY, '-r', 'echo "quick"; exit(3);'], ['/no/such/program']], 10);
    same([[0, 'slow'], [3, 'quick'], [127, "Couldn't start /no/such/program."]], array_map(fn($x) => [$x['code'], $x['out']], $r));
});

test('Activity: repositories from remotes and by name', function () use ($tmp) {
    same('acidtumbleweed/xe-tube', Activity::RepoOf('https://github.com/acidtumbleweed/xe-tube.git'));
    same('Owner/Name', Activity::RepoOf('https://github.com/Owner/Name/'));
    same(null, Activity::RepoOf('https://gitlab.com/a/b'));
    same(null, Activity::RepoOf(null));
    check(Activity::ValidRepo('a/b') && !Activity::ValidRepo('a/b/c') && !Activity::ValidRepo('../x') && !Activity::ValidRepo('a b/c'));
    $store = new Store("$tmp/activity.sqlite");
    $act = new Activity($store, "$tmp/activity-cache");
    $act->Add('https://github.com/acme/widgets');
    $act->Add('acme/widgets');   // the same one twice
    $act->Add('Acme/Tools');
    throws(fn() => $act->Add('nope'), 'owner/name');
    same(['acme/widgets', 'Acme/Tools'], $act->Added());
    same(['Acme/Tools', 'acme/widgets'], array_map(fn($r) => $r['repo'], $act->Repos()));
    $act->Remove('ACME/widgets');
    same(['Acme/Tools'], $act->Added());
    // An app with a GitHub remote joins by itself (and isn't listed twice when also added by name)
    mkdir("$tmp/act-app");
    Git::Init("$tmp/act-app");
    Git::Run("$tmp/act-app", ['remote', 'add', 'origin', 'https://github.com/acme/tools.git']);
    $store->AddProject("$tmp/act-app");
    $repos = $act->Repos();
    same(1, count($repos));
    same(["$tmp/act-app", false], [$repos[0]['project'], $repos[0]['added']]);
});

test('Activity::Parse reads gh api -i answers: 200 with ETag and rate limit, 304, errors, not signed in', function () {
    $r = Activity::Parse("HTTP/2.0 200 OK\r\nEtag: W/\"abc\"\r\nX-Ratelimit-Remaining: 4990\r\nX-Ratelimit-Reset: 1700000000\r\n\r\n{\"total_count\": 1, \"workflow_runs\": []}\n");
    same([200, 'W/"abc"', 4990, 1700000000, 1], [$r['status'], $r['etag'], $r['remaining'], $r['reset'], $r['body']['total_count']]);
    same(304, Activity::Parse("HTTP/1.1 304 Not Modified\r\nEtag: W/\"abc\"\r\n\r\n")['status']);
    $r = Activity::Parse("HTTP/1.1 404 Not Found\r\nContent-Type: application/json\r\n\r\n{\"message\":\"Not Found\",\"status\":\"404\"}gh: Not Found (HTTP 404)\n");
    same([404, 'Not Found'], [$r['status'], $r['message']]);
    $r = Activity::Parse("To get started with GitHub CLI, please run:  gh auth login\n");
    same(0, $r['status']);
    check(str_contains($r['message'], 'gh auth login'));
});

test('Activity::Snapshot: runs, running, pull requests with checks, 304s kept, a repository that fails', function () use ($tmp) {
    $store = new Store("$tmp/activity2.sqlite");
    $act = new Activity($store, "$tmp/activity-cache2");
    $act->Add('acme/app');
    $act->Add('acme/gone');
    $calls = [];
    $runs = ['workflow_runs' => [
        ['id' => 11, 'name' => 'tests', 'display_title' => 'Fix it', 'status' => 'in_progress', 'conclusion' => null, 'event' => 'push', 'head_branch' => 'main', 'run_number' => 7, 'run_attempt' => 1,
            'run_started_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 90), 'created_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 100), 'updated_at' => gmdate('Y-m-d\TH:i:s\Z'), 'html_url' => 'https://github.com/acme/app/actions/runs/11', 'actor' => ['login' => 'ada'], 'path' => '.github/workflows/tests.yml'],
        ['id' => 10, 'name' => 'tests', 'display_title' => 'Older', 'status' => 'completed', 'conclusion' => 'failure', 'event' => 'push', 'head_branch' => 'main', 'run_number' => 6, 'run_attempt' => 2,
            'run_started_at' => '2026-12-01T10:00:00Z', 'created_at' => '2026-12-01T10:00:00Z', 'updated_at' => '2026-12-01T10:02:30Z', 'html_url' => 'https://github.com/acme/app/actions/runs/10', 'actor' => ['login' => 'ada'], 'path' => '.github/workflows/tests.yml'],
    ]];
    $pulls = [['number' => 3, 'title' => 'Update phpxe to v0.1.3 (tests failed)', 'draft' => false, 'user' => ['login' => 'github-actions[bot]'], 'head' => ['ref' => 'phpxe-update/v0.1.3', 'sha' => 'abc123'], 'base' => ['ref' => 'main'], 'updated_at' => '2026-12-18T18:00:00Z', 'html_url' => 'https://github.com/acme/app/pull/3']];
    $checks = ['total_count' => 2, 'check_runs' => [['name' => 'tests (ubuntu)', 'status' => 'completed', 'conclusion' => 'success'], ['name' => 'tests (windows)', 'status' => 'completed', 'conclusion' => 'failure']]];
    $answer = fn(int $status, array $body, string $etag = '"e1"') => ['code' => $status >= 400 ? 1 : 0, 'out' => "HTTP/2.0 $status X\r\nEtag: $etag\r\nX-Ratelimit-Remaining: " . (4000 - count($calls)) . "\r\n\r\n" . json_encode($body)];
    Activity::$gh = function (array $argv) use (&$calls, $runs, $pulls, $checks, $answer) {
        $calls[] = $argv;
        $path = end($argv);
        $conditional = in_array('If-None-Match: "e1"', $argv, true);
        return match (true) {
            str_starts_with($path, 'repos/acme/gone/') => ['code' => 1, 'out' => "HTTP/2.0 404 Not Found\r\n\r\n{\"message\":\"Not Found\"}gh: Not Found (HTTP 404)"],
            $conditional => ['code' => 1, 'out' => "HTTP/2.0 304 Not Modified\r\nEtag: \"e1\"\r\n\r\n"],
            str_contains($path, '/actions/runs?') => $answer(200, $runs),
            str_contains($path, '/pulls?') => $answer(200, $pulls),
            str_contains($path, '/check-runs') => $answer(200, $checks),
            default => ['code' => 1, 'out' => "unexpected $path"],
        };
    };
    try
    {
        $s = $act->Snapshot();
        same(['acme/app', 'acme/gone'], array_map(fn($r) => $r['repo'], $s['repos']));
        same(1, count($s['running']));
        same(['running', true, 'tests', 'Fix it', 'ada', 'tests.yml'], [$s['running'][0]['state'], $s['running'][0]['active'], $s['running'][0]['name'], $s['running'][0]['title'], $s['running'][0]['actor'], $s['running'][0]['workflow']]);
        same(2, count($s['runs']));
        $old = $s['runs'][1];
        same(['failure', false, 150, 2], [$old['state'], $old['active'], $old['seconds'], $old['attempt']]);
        same(1, count($s['pulls']));
        same(['failure', 2, ['tests (windows)']], [$s['pulls'][0]['checks']['state'], $s['pulls'][0]['checks']['total'], $s['pulls'][0]['checks']['failed']]);
        same('phpxe-update/v0.1.3', $s['pulls'][0]['head']);
        same([['repo' => 'acme/gone', 'error' => 'Not Found']], $s['problems']);
        check($s['signedIn']);
        check($s['rate']['remaining'] > 0);
        // Asked again: every call carries the ETag, GitHub says 304, and the answer kept from last time is used.
        $before = count($calls);
        $s2 = $act->Snapshot();
        $again = array_slice($calls, $before);
        check(count(array_filter($again, fn($c) => in_array('If-None-Match: "e1"', $c, true))) === 3, 'the three good answers are asked for conditionally');
        same($s['pulls'][0]['checks'], $s2['pulls'][0]['checks']);
        same(2, count($s2['runs']));
    }
    finally
    {
        Activity::$gh = null;
    }
});

test('Activity::Branches: merged, closed and behind branches offered; the default, protected, open and ahead ones not', function () use ($tmp) {
    $store = new Store("$tmp/activity3.sqlite");
    $act = new Activity($store, "$tmp/activity-cache3");
    $act->Add('acme/app');
    $act->Add('acme/gone');
    $calls = [];
    $answer = fn(int $status, array $body) => ['code' => $status >= 400 ? 1 : 0, 'out' => "HTTP/2.0 $status X\r\nX-Ratelimit-Remaining: 4000\r\n\r\n" . json_encode($body)];
    $branches = [
        ['name' => 'main', 'commit' => ['sha' => 'm1'], 'protected' => false],
        ['name' => 'release', 'commit' => ['sha' => 'r1'], 'protected' => true],
        ['name' => 'phpxe-update/v0.1.5', 'commit' => ['sha' => 'p5'], 'protected' => false],
        ['name' => 'phpxe-update/v0.1.6', 'commit' => ['sha' => 'p6'], 'protected' => false],
        ['name' => 'feature/x', 'commit' => ['sha' => 'f1'], 'protected' => false],
        ['name' => 'old-fix', 'commit' => ['sha' => 'o1'], 'protected' => false],
        ['name' => 'wip', 'commit' => ['sha' => 'w1'], 'protected' => false],
        ['name' => 'bad name', 'commit' => ['sha' => 'b1'], 'protected' => false],
    ];
    $open = [['number' => 9, 'head' => ['ref' => 'phpxe-update/v0.1.6', 'sha' => 'p6'], 'base' => ['ref' => 'main'], 'title' => 'Update phpxe to v0.1.6', 'updated_at' => '2026-12-18T20:00:00Z', 'html_url' => 'https://github.com/acme/app/pull/9']];
    $closed = [
        ['number' => 3, 'head' => ['ref' => 'phpxe-update/v0.1.5'], 'title' => 'Update phpxe to v0.1.5', 'merged_at' => '2026-12-18T18:40:00Z', 'closed_at' => '2026-12-18T18:40:00Z', 'html_url' => 'https://github.com/acme/app/pull/3'],
        ['number' => 5, 'head' => ['ref' => 'feature/x'], 'title' => 'Try x', 'merged_at' => null, 'closed_at' => '2026-12-17T10:00:00Z', 'html_url' => 'https://github.com/acme/app/pull/5'],
        ['number' => 1, 'head' => ['ref' => 'phpxe-update/v0.1.5'], 'title' => 'older proposal', 'merged_at' => null, 'closed_at' => '2026-12-10T10:00:00Z', 'html_url' => 'https://github.com/acme/app/pull/1'],
    ];
    Activity::$gh = function (array $argv) use (&$calls, $answer, $branches, $open, $closed) {
        $calls[] = $argv;
        $path = end($argv);
        return match (true) {
            str_starts_with($path, 'repos/acme/gone') => ['code' => 1, 'out' => "HTTP/2.0 404 Not Found\r\n\r\n{\"message\":\"Not Found\"}gh: Not Found (HTTP 404)"],
            $path === 'repos/acme/app' => $answer(200, ['default_branch' => 'main', 'delete_branch_on_merge' => false]),
            str_contains($path, '/branches?') => $answer(200, $branches),
            str_contains($path, '/pulls?state=open') => $answer(200, $open),
            str_contains($path, '/pulls?state=closed') => $answer(200, $closed),
            $path === 'repos/acme/app/compare/main...old-fix' => $answer(200, ['status' => 'behind', 'ahead_by' => 0, 'behind_by' => 4, 'merge_base_commit' => ['commit' => ['committer' => ['date' => '2026-12-01T09:00:00Z']]]]),
            $path === 'repos/acme/app/compare/main...wip' => $answer(200, ['status' => 'ahead', 'ahead_by' => 2, 'behind_by' => 0]),
            in_array('DELETE', $argv, true) => str_contains($path, 'old-fix') ? ['code' => 1, 'out' => "{\"message\":\"Reference does not exist\"}gh: Reference does not exist (HTTP 422)"] : ['code' => 0, 'out' => ''],
            in_array('PATCH', $argv, true) => ['code' => 0, 'out' => "true\n"],
            default => ['code' => 1, 'out' => "unexpected $path"],
        };
    };
    try
    {
        $b = $act->Branches();
        same(['acme/app', 'acme/gone'], array_column($b['repos'], 'repo'));
        $app = $b['repos'][0];
        same(['main', false, '', 1], [$app['default'], $app['autoDelete'], $app['error'], $app['other']], 'wip has work of its own');
        same(['phpxe-update/v0.1.5', 'feature/x', 'old-fix'], array_column($app['branches'], 'name'));
        same(['merged', 'closed', 'behind'], array_column($app['branches'], 'reason'));
        same([3, 5, null], array_map(fn($x) => $x['pull']['number'] ?? null, $app['branches']));
        same('2026-12-01T09:00:00Z', $app['branches'][2]['when']);
        same(3, $b['total']);
        same('Not Found', $b['repos'][1]['error']);
        check(!array_filter($calls, fn($c) => str_contains(end($c), 'compare/main...feature/x')), 'a branch with a pull request isn\'t compared');
        check(!array_filter($calls, fn($c) => str_contains(end($c), 'compare/main...release')), 'a protected branch isn\'t compared');

        // Deleting: the default branch and one with an open pull request are refused before anything is sent; a failure is reported per branch.
        $r = $act->DeleteBranches([['repo' => 'acme/app', 'name' => 'phpxe-update/v0.1.5'], ['repo' => 'acme/app', 'name' => 'main'], ['repo' => 'acme/app', 'name' => 'phpxe-update/v0.1.6'], ['repo' => 'acme/app', 'name' => 'old-fix'], ['repo' => 'acme/app', 'name' => 'old-fix']]);
        same([['repo' => 'acme/app', 'name' => 'phpxe-update/v0.1.5']], $r['deleted']);
        same(['main', 'phpxe-update/v0.1.6', 'old-fix'], array_column($r['failed'], 'name'));
        check(str_contains($r['failed'][0]['error'], 'default branch') && str_contains($r['failed'][1]['error'], 'open pull request') && str_contains($r['failed'][2]['error'], 'Reference does not exist'));
        $deletes = array_values(array_filter($calls, fn($c) => in_array('DELETE', $c, true)));
        same([['gh', 'api', '-X', 'DELETE', 'repos/acme/app/git/refs/heads/phpxe-update/v0.1.5'], ['gh', 'api', '-X', 'DELETE', 'repos/acme/app/git/refs/heads/old-fix']], $deletes);
        throws(fn() => $act->DeleteBranches([['repo' => 'acme/app', 'name' => '../main']]), 'Which branch');
        throws(fn() => $act->DeleteBranches([['repo' => 'acme/app', 'name' => '-x']]), 'Which branch');
        throws(fn() => $act->DeleteBranches([]), 'Tick');

        // The auto-delete setting: one repository, or every one watched.
        same([['repo' => 'acme/app', 'on' => true, 'error' => '']], $act->SetAutoDelete(['acme/app'], true));
        $patch = array_values(array_filter($calls, fn($c) => in_array('PATCH', $c, true)));
        same(['gh', 'api', '-X', 'PATCH', 'repos/acme/app', '-F', 'delete_branch_on_merge=true', '--jq', '.delete_branch_on_merge'], $patch[0]);
        $all = $act->SetAutoDelete([], true);
        same(['acme/app', 'acme/gone'], array_column($all, 'repo'));
        throws(fn() => $act->SetAutoDelete(['nope'], true), 'owner/name');
        check(Activity::ValidRef('phpxe-update/v0.1.5') && Activity::ValidRef('a.b-c_d') && !Activity::ValidRef('a..b') && !Activity::ValidRef('-x') && !Activity::ValidRef('a b') && !Activity::ValidRef('x/') && !Activity::ValidRef('x.lock'));
    }
    finally
    {
        Activity::$gh = null;
    }
});

test('Activity::Dispatch reads workflow_dispatch and its inputs from a workflow file', function () {
    $yaml = "name: Notify\non:\n  push:\n    tags: ['v*']\n  workflow_dispatch:\n    inputs:\n      version:\n        description: 'Version to announce, like 0.1.3 (default: the latest tag)'\n        required: false\n        default: ''\n      kind:\n        type: choice\n        options:\n          - all\n          - some\n        default: all\n      dry:\n        type: boolean\n        required: true\n        description: \"Only say what would happen\"\n\npermissions: {}\njobs:\n  x:\n    runs-on: ubuntu-latest\n";
    $d = Activity::Dispatch($yaml);
    check($d['dispatch']);
    same(['version', 'kind', 'dry'], array_column($d['inputs'], 'name'));
    same(['string', 'choice', 'boolean'], array_column($d['inputs'], 'type'));
    same(['all', 'some'], $d['inputs'][1]['options']);
    same('all', $d['inputs'][1]['default']);
    same([true, 'Only say what would happen'], [$d['inputs'][2]['required'], $d['inputs'][2]['description']]);
    same('Version to announce, like 0.1.3 (default: the latest tag)', $d['inputs'][0]['description']);
    same(['dispatch' => true, 'inputs' => []], Activity::Dispatch("on: [push, workflow_dispatch]\njobs: {}\n"));
    same(['dispatch' => true, 'inputs' => []], Activity::Dispatch("on:\n  workflow_dispatch:\n  push:\n"));
    same(['dispatch' => false, 'inputs' => []], Activity::Dispatch("on:\n  push:\n    tags: ['v*']\njobs: {}\n"));
    same(['dispatch' => false, 'inputs' => []], Activity::Dispatch("on:\n  workflow_call:\n    inputs:\n      version:\n        type: string\n"));
});

test('Activity actions are gh argument lists with checked names and numbers', function () use ($tmp) {
    $store = new Store("$tmp/activity3.sqlite");
    $act = new Activity($store, "$tmp/activity-cache3");
    $calls = [];
    Activity::$gh = function (array $argv) use (&$calls) {
        $calls[] = $argv;
        $path = end($argv);
        if ($argv[1] === 'api' && str_ends_with($path, '/actions/workflows?per_page=100'))
            return ['code' => 0, 'out' => "HTTP/2.0 200 OK\r\n\r\n" . json_encode(['workflows' => [
                ['id' => 1, 'name' => 'Notify consumers', 'path' => '.github/workflows/notify.yml', 'state' => 'active'],
                ['id' => 2, 'name' => 'Release', 'path' => '.github/workflows/release.yml', 'state' => 'active'],
                ['id' => 3, 'name' => 'Old', 'path' => '.github/workflows/old.yml', 'state' => 'disabled_manually']]])];
        if ($argv[1] === 'api' && preg_match('~^repos/[^/]+/[^/]+$~', $path))
            return ['code' => 0, 'out' => "HTTP/2.0 200 OK\r\n\r\n" . json_encode(['default_branch' => 'trunk'])];
        if ($argv[1] === 'api' && str_contains($path, '/contents/'))
            return ['code' => 0, 'out' => "HTTP/2.0 200 OK\r\n\r\n" . json_encode(['encoding' => 'base64', 'content' => base64_encode(str_ends_with($path, 'notify.yml')
                ? "on:\n  workflow_dispatch:\n    inputs:\n      version:\n        default: ''\n      repos:\n        required: true\n" : "on:\n  push:\n")])];
        return ['code' => 0, 'out' => ''];
    };
    try
    {
        same('Started again.', $act->Rerun('acme/app', 42, false));
        same(['gh', 'run', 'rerun', '42', '-R', 'acme/app'], end($calls));
        $act->Rerun('acme/app', 42, true);
        same(['gh', 'run', 'rerun', '42', '-R', 'acme/app', '--failed'], end($calls));
        $act->Cancel('acme/app', 42);
        same(['gh', 'run', 'cancel', '42', '-R', 'acme/app'], end($calls));
        throws(fn() => $act->Cancel('acme/app', 0), 'number');
        throws(fn() => $act->Rerun('acme/app; rm -rf /', 1, false), 'repository');
        $act->Merge('acme/app', 7, 'squash', true);
        same(['gh', 'pr', 'merge', '7', '-R', 'acme/app', '--squash', '--delete-branch'], end($calls));
        throws(fn() => $act->Merge('acme/app', 7, 'fast', false), 'squash');
        $act->Close('acme/app', 7);
        same(['gh', 'pr', 'close', '7', '-R', 'acme/app'], end($calls));
        $w = $act->Workflows('acme/app');
        same('trunk', $w['branch']);
        same(['notify.yml', 'release.yml'], array_column($w['workflows'], 'file'));
        same([true, false], array_column($w['workflows'], 'dispatch'));
        same(['version', 'repos'], array_column($w['workflows'][0]['inputs'], 'name'));
        same('Started Notify consumers on trunk.', $act->Start('acme/app', 'notify.yml', 'trunk', ['version' => '0.1.3', 'repos' => 'acme/x acme/y', 'bogus' => 'dropped']));
        same(['gh', 'workflow', 'run', 'notify.yml', '-R', 'acme/app', '--ref', 'trunk', '-f', 'version=0.1.3', '-f', 'repos=acme/x acme/y'], end($calls));
        throws(fn() => $act->Start('acme/app', 'notify.yml', 'trunk', ['version' => '']), 'repos is required');
        throws(fn() => $act->Start('acme/app', 'release.yml', 'trunk', []), 'started by hand');
        throws(fn() => $act->Start('acme/app', 'nope.yml', 'trunk', []), 'no workflow');
        throws(fn() => $act->Start('acme/app', 'notify.yml', '--upload-pack=x', []), 'branch');
    }
    finally
    {
        Activity::$gh = null;
    }
});

test('GitHub: sources, clone folders and gh\'s messages', function () use ($tmp) {
    // Paths: full or not, on this system and on Windows; one way of writing them.
    check(Paths::IsAbsolute('/home/me/app', false) && Paths::IsAbsolute('/home/me/app', true));
    check(!Paths::IsAbsolute('dev/app', false) && !Paths::IsAbsolute('dev/app', true) && !Paths::IsAbsolute('', true));
    check(Paths::IsAbsolute('C:/dev', true) && Paths::IsAbsolute('C:\\dev\\app', true) && Paths::IsAbsolute('c:', true) && Paths::IsAbsolute('\\\\server\\share\\x', true));
    check(!Paths::IsAbsolute('C:/dev', false), 'a folder called C: on Linux');
    check(!Paths::IsAbsolute('C:dev', true) && !Paths::IsAbsolute('1:/x', true));
    same('C:/dev/app', Paths::Clean('C:\\dev\\app\\', true));
    same('C:/dev/app', Paths::Clean(' C:/dev/app/ ', true));
    same('C:/', Paths::Clean('C:\\', true));
    same('//server/share/x', Paths::Clean('\\\\server\\share\\x', true));
    same('/home/me/app', Paths::Clean('/home/me/app/', false));
    same('/', Paths::Clean('/', false));
    same('', Paths::Clean('  ', false));
    same('a\\b', Paths::Clean('a\\b', false), 'a backslash is a letter on Linux');
    check(Paths::IsAbsolute(Paths::Home()) && !str_ends_with(Paths::Home(), '/'));
    same('C:\\dev\\app', Paths::Plain('\\\\?\\C:\\dev\\app'));
    same('\\\\server\\share\\app', Paths::Plain('\\\\?\\UNC\\server\\share\\app'));
    same('/home/me/php', Paths::Plain('/home/me/php'));
    check(GitHub::ValidSource('acidtumbleweed/xe-developer'));
    check(GitHub::ValidSource('https://github.com/a/b.git'));
    check(!GitHub::ValidSource('a/b; rm -rf /'));
    throws(fn() => GitHub::CloneSteps('a/b', 'relative/folder'), 'a full path');
    throws(fn() => GitHub::CloneSteps('a/b', "$tmp/../x"), 'a full path');
    same("$tmp/x", GitHub::CloneSteps('a/b', "$tmp/x/")[0]['argv'][array_key_last(GitHub::CloneSteps('a/b', "$tmp/x/")[0]['argv'])], 'a trailing slash is dropped');
    throws(fn() => GitHub::CloneSteps('a/b', "$tmp/app"), 'already has');
    same('Not Found (HTTP 404)', GitHub::Problem("{\"message\":\"Not Found\"}gh: Not Found (HTTP 404)\n"));
    same(['git', 'clone', 'https://example.com/x.git', "$tmp/x"], GitHub::CloneSteps('https://example.com/x.git', "$tmp/x")[0]['argv']);
});

test('GitHub: publishing = gh repo create + push, then the topic built-with-phpxe on the new repository', function () use ($tmp) {
    $root = "$tmp/publish-me";
    mkdir($root, 0777, true);
    file_put_contents("$root/README.md", "# Mine\n");
    Git::Init($root);
    Git::SetIdentity($root, 'Test Person', 'test@example.com');
    if (!GitHub::Installed())
    {
        throws(fn() => GitHub::PublishSteps($root, 'mine', true), 'GitHub CLI');
        return;
    }
    throws(fn() => GitHub::PublishSteps($root, 'bad name', true), 'letters, digits');
    throws(fn() => GitHub::PublishSteps($root, 'mine', true), 'first commit');
    Git::Commit($root, 'First', null);
    $steps = GitHub::PublishSteps($root, 'mine', true);
    same(2, count($steps));
    same(['gh', 'repo', 'create', 'mine', '--private', '--source', $root, '--remote', 'origin', '--push'], $steps[0]['argv']);
    same(['gh', 'repo', 'edit', '--add-topic', 'built-with-phpxe'], $steps[1]['argv'], 'the topic, with no repository named');
    same($root, $steps[1]['cwd'], 'in the folder: its new origin says which repository');
    same('--public', GitHub::PublishSteps($root, 'mine', false)[0]['argv'][4]);
    same('acme/mine', GitHub::PublishSteps($root, 'acme/mine', true)[0]['argv'][3], 'an organisation\'s repository');
    throws(fn() => GitHub::PublishSteps($root, 'a/b/c', true), 'letters, digits');
    Git::Run($root, ['remote', 'add', 'origin', 'https://github.com/someone/mine.git']);
    throws(fn() => GitHub::PublishSteps($root, 'mine', true), 'already has a remote');
});

// endregion

// region plugins and the marketplace

test('The bundled plugins list reads cleanly', function () {
    $list = Marketplace::Parse(file_get_contents(Marketplace::Bundled()), Marketplace::DEFAULT_SOURCES[0]);
    same('', $list['error']);
    $bulma = array_column($list['plugins'], null, 'name')['acidtumbleweed/phpxe-bulma'] ?? null;
    check($bulma !== null, 'phpxe-bulma missing');
    same('https://github.com/acidtumbleweed/phpxe-bulma', $bulma['repository']);
    check(in_array('bulma-button', $bulma['components'], true));
});

test('A list\'s bad entries are left out', function () {
    $list = Marketplace::Parse(json_encode(['name' => 'Mine', 'plugins' => [
        ['name' => 'good/phpxe-charts', 'repository' => 'https://github.com/good/phpxe-charts', 'constraint' => '^1.0', 'tags' => ['Charts', 'bad tag!'], 'components' => ['chart-bar', '<script>']],
        ['name' => 'Not A Name'],
        ['name' => 'evil/x', 'repository' => 'file:///etc'],
        ['name' => 'evil/y', 'repository' => 'https://x.test/a; rm -rf /'],
        ['name' => 'good/phpxe-charts', 'title' => 'duplicate'],
        'nonsense',
    ]]), 'https://example.com/list.json');
    same(['good/phpxe-charts'], array_column($list['plugins'], 'name'));
    same(['charts'], $list['plugins'][0]['tags']);
    same(['chart-bar'], $list['plugins'][0]['components']);
    same('Charts', $list['plugins'][0]['title']);
    same('Mine', $list['name']);
    check(Marketplace::Parse('{"nope":1}', 'https://x.test/')['error'] !== '');
});

test('Sources: added after reading, ordered, the first listing wins, the default works offline', function () use ($tmp) {
    $store = new Store("$tmp/market.sqlite");
    $market = new Marketplace($store, "$tmp/cache");
    $lists = [
        'https://one.test/plugins.json' => json_encode(['name' => 'One', 'plugins' => [['name' => 'a/phpxe-x', 'title' => 'From one']]]),
        'https://two.test/plugins.json' => json_encode(['name' => 'Two', 'plugins' => [['name' => 'a/phpxe-x', 'title' => 'From two'], ['name' => 'b/phpxe-y']]]),
    ];
    Tool::$fetch = fn(string $url) => $lists[$url] ?? null;
    try
    {
        $market->SetPackagist(false);
        same(Marketplace::DEFAULT_SOURCES, $market->Sources());
        $default = $market->Read(Marketplace::DEFAULT_SOURCES[0], true);
        check($default['copy'] && $default['plugins'], 'the bundled copy should stand in');
        throws(fn() => $market->AddSource('http://insecure.test/x.json'), 'https');
        throws(fn() => $market->AddSource('https://missing.test/x.json'));
        $market->AddSource('https://two.test/plugins.json');
        $market->AddSource('https://one.test/plugins.json');
        throws(fn() => $market->AddSource('https://one.test/plugins.json'), 'already');
        $titles = array_column($market->Plugins(true), 'title', 'name');
        same('From two', $titles['a/phpxe-x']);
        $market->MoveSource('https://one.test/plugins.json', -1);
        same('From one', array_column($market->Plugins(), 'title', 'name')['a/phpxe-x']);
        $market->RemoveSource('https://one.test/plugins.json');
        check($market->Find('b/phpxe-y') !== null);
        $market->ResetSources();
        same(Marketplace::DEFAULT_SOURCES, $market->Sources());
    }
    finally
    {
        Tool::$fetch = null;
    }
});

test('Adding a plugin from Git: a VCS repository, then composer require --dev, then the build', function () use ($tmp) {
    file_put_contents("$tmp/app/composer.json", '{}');
    $steps = Plugins::AddSteps(['path' => "$tmp/app", 'kind' => 'app', 'manifest' => ['dev' => ['run' => ['vendor/bin/phpxe build pages build']]]], 'acidtumbleweed/phpxe-bulma', 'https://github.com/acidtumbleweed/phpxe-bulma', 'dev-main');
    same(['composer', 'config', 'repositories.acidtumbleweed-phpxe-bulma', 'vcs', 'https://github.com/acidtumbleweed/phpxe-bulma'], $steps[0]['argv']);
    same('acidtumbleweed/phpxe-bulma:dev-main', end($steps[1]['argv']));
    same('vendor/bin/phpxe', $steps[2]['argv'][0]);
    throws(fn() => Plugins::AddSteps(['path' => "$tmp/app", 'kind' => 'app'], 'Bad Name'));
    throws(fn() => Plugins::AddSteps(['path' => "$tmp/app", 'kind' => 'app'], 'a/b', 'ftp://x'));
});

test('Kinds: libraries, desktop services and xepress lists read as listings of their own', function () {
    $list = Marketplace::Parse(file_get_contents(Marketplace::Bundled()), Marketplace::DEFAULT_SOURCES[0]);
    $byKey = array_column($list['plugins'], null, 'key');
    $schema = $byKey['library:acidtumbleweed/phpxe-schema'] ?? null;
    check($schema !== null, 'phpxe-schema missing');
    same('require', $schema['install']);
    same(['schema-report'], $schema['components']);
    same('dev', $byKey['components:acidtumbleweed/phpxe-bulma']['install']);
    $agent = $byKey['service:com.acidtumbleweed.xeagent'] ?? null;
    check($agent !== null, 'xe-agent missing');
    same('manifest', $agent['install']);
    same('XeAgent.php', $agent['clientName']);

    $mine = Marketplace::Parse(json_encode(['plugins' => [
        ['name' => 'a/lib', 'kind' => 'library', 'install' => 'dev'],
        ['name' => 'a/b', 'kind' => 'nonsense'],
        ['name' => 'not-an-id', 'kind' => 'service'],
        ['name' => 'com.x.app', 'kind' => 'service', 'client' => 'https://x.test/c/evil.sh'],
        ['name' => 'com.x.other', 'kind' => 'service', 'client' => 'https://x.test/c/Other.php'],
    ]]), 'https://x.test/list.json');
    same(['library:a/lib', 'service:com.x.app', 'service:com.x.other'], array_column($mine['plugins'], 'key'));
    same('dev', $mine['plugins'][0]['install']);
    same('', $mine['plugins'][1]['client']);
    same('Other.php', $mine['plugins'][2]['clientName']);

    $xepress = Marketplace::Parse(json_encode(['xepress-plugins' => 1, 'name' => 'xepress', 'plugins' => [
        ['slug' => 'boards', 'name' => 'Boards', 'versions' => [
            ['version' => '1.0.0', 'stable' => true, 'download' => 'boards-1.0.0.zip', 'sha256' => str_repeat('a', 64)],
            ['version' => '1.1.0', 'stable' => true, 'download' => 'boards-1.1.0.zip', 'sha256' => str_repeat('b', 64), 'requires' => ['xepress' => '>=0.3.0']],
            ['version' => '2.0.0-beta', 'stable' => false, 'download' => 'boards-2.0.0.zip'],
        ]],
        ['slug' => 'Bad Slug!', 'versions' => []],
    ]]), 'https://raw.test/x/main/marketplace/plugins.json');
    same(1, count($xepress['plugins']));
    $boards = $xepress['plugins'][0];
    same(['xepress:boards', 'Boards', '1.1.0', 'site'], [$boards['key'], $boards['title'], $boards['version'], $boards['install']]);
    same('https://raw.test/x/main/marketplace/boards-1.1.0.zip', $boards['download']);
    same(['xepress' => '>=0.3.0'], $boards['requires']);
});

test('One name, several kinds: Packagist\'s copy of a listed library isn\'t a second listing', function () use ($tmp) {
    $market = new Marketplace(new Store("$tmp/kinds.sqlite"), "$tmp/cache-kinds");
    $sources = [
        ['name' => 'Ours', 'url' => 'https://o.test/', 'plugins' => [Marketplace::Clean(['name' => 'a/schema', 'kind' => 'library'])]],
        ['name' => 'Packagist', 'url' => 'packagist', 'plugins' => [Marketplace::Clean(['name' => 'a/schema']), Marketplace::Clean(['name' => 'a/other'])]],
    ];
    $all = $market->Plugins(false, $sources);
    same(['library:a/schema', 'components:a/other'], array_column($all, 'key'));
});

test('A library is added with composer require (no --dev)', function () use ($tmp) {
    file_put_contents("$tmp/app/composer.json", '{}');
    $steps = Plugins::AddSteps(['path' => "$tmp/app", 'kind' => 'app'], 'acidtumbleweed/phpxe-schema', 'https://github.com/acidtumbleweed/phpxe-schema', 'dev-main', false);
    same(['composer', 'require', '--no-progress', 'acidtumbleweed/phpxe-schema:dev-main'], $steps[1]['argv']);
});

test('A desktop service goes into the manifest\'s requires, its client into lib/, and out again', function () use ($tmp) {
    $root = "$tmp/svc-app";
    @mkdir("$root/src", 0777, true);
    file_put_contents("$root/phpxe-desktop.json", "{\n    \"id\": \"com.me.notes\",\n    \"name\": \"Notes\",\n    \"php\": {\"ini\": {}}\n}\n");
    $listing = Marketplace::Clean(['name' => 'com.acidtumbleweed.xeagent', 'kind' => 'service', 'title' => 'xe-agent', 'constraint' => '^0.2',
        'client' => 'https://raw.githubusercontent.com/acidtumbleweed/xe-agent/main/client/XeAgent.php']);
    Tool::$fetch = fn(string $url) => "<?php\n// client\n";
    try
    {
        $message = Plugins::AddService($root, $listing);
        check(str_contains($message, 'lib/XeAgent.php'), $message);
        same("<?php\n// client\n", file_get_contents("$root/lib/XeAgent.php"));
        same(['com.acidtumbleweed.xeagent' => '^0.2'], Plugins::Services($root));
        check(str_contains(file_get_contents("$root/phpxe-desktop.json"), '"ini": {}'), 'an empty object must stay an object');
        // Again: the client's already there, nothing is overwritten.
        file_put_contents("$root/lib/XeAgent.php", '<?php // mine');
        check(str_contains(Plugins::AddService($root, $listing), 'already has lib/XeAgent.php'));
        same('<?php // mine', file_get_contents("$root/lib/XeAgent.php"));
        throws(fn() => Plugins::AddService($root, Marketplace::Clean(['name' => 'com.me.notes', 'kind' => 'service'])), 'this app');
        Plugins::RemoveService($root, 'com.acidtumbleweed.xeagent');
        same([], Plugins::Services($root));
        check(!str_contains(file_get_contents("$root/phpxe-desktop.json"), 'requires'));
        throws(fn() => Plugins::RemoveService($root, 'com.acidtumbleweed.xeagent'), 'require');
        @mkdir("$tmp/no-manifest", 0777, true);
        throws(fn() => Plugins::AddService("$tmp/no-manifest", $listing), 'phpxe-desktop app');
    }
    finally
    {
        Tool::$fetch = null;
    }
});

// endregion

// region php runtimes

test('xe-deploy is found where phpxe-desktop installs apps, and started with the app\'s folder', function () use ($tmp) {
    $data = "$tmp/deploy-data";
    putenv("XDG_DATA_HOME=$data");
    if (Places::IsWindows())
        putenv("LOCALAPPDATA=$data");
    try
    {
        $dir = Places::AppsDir() . '/' . XeDeveloper\Deploy::ID;
        $exe = "$dir/" . Places::Exe('xe-deploy');
        if (XeDeveloper\Proc::Which('xe-deploy') === null)
            same(null, XeDeveloper\Deploy::Find(), 'not installed');
        @mkdir($dir, 0700, true);
        file_put_contents($exe, "#!/bin/sh\n");
        chmod($exe, 0755);
        file_put_contents("$dir/installed.json", json_encode(['id' => XeDeveloper\Deploy::ID, 'file' => $exe]));
        same($exe, XeDeveloper\Deploy::Find());
        $started = null;
        XeDeveloper\Deploy::$starter = function (array $argv) use (&$started) { $started = $argv; return true; };
        check(XeDeveloper\Deploy::Open('/some/app'));
        same([$exe, '/some/app'], $started);
    }
    finally
    {
        XeDeveloper\Deploy::$starter = null;
        putenv("XDG_DATA_HOME=$tmp/home/.local/share");
        if (Places::IsWindows())
            putenv("LOCALAPPDATA=$tmp/home/AppData/Local");
    }
});

test('Runtimes: static-php.dev\'s listing, newest patch of each version for this machine', function () {
    $listing = '<a href="php-8.3.9-cli-linux-x86_64.tar.gz">…</a> <a href="php-8.3.14-cli-linux-x86_64.tar.gz"></a>'
        . '<a href="php-8.4.2-cli-linux-x86_64.tar.gz"></a> <a href="php-8.4.2-cli-linux-aarch64.tar.gz"></a> <a href="php-7.4.33-cli-linux-x86_64.tar.gz"></a>'
        . '<a href="php-8.3.14-fpm-linux-x86_64.tar.gz"></a>';
    $b = Runtimes::StaticBuilds($listing, 'x86_64');
    same(['8.4.2', '8.3.14'], array_column($b, 'version'));
    same(Runtimes::STATIC_PHP . 'php-8.3.14-cli-linux-x86_64.tar.gz', $b[1]['url']);
    same(['8.4.2'], array_column(Runtimes::StaticBuilds($listing, 'aarch64'), 'version'));
});

test('Runtimes: what\'s stored and configured is read from phpxe-desktop\'s own files', function () use ($tmp) {
    $dir = Runtimes::StoreDir() . '/php-8.3.14-static';
    mkdir("$dir/bin", 0777, true);
    file_put_contents("$dir/bin/php", str_repeat('x', 1000));
    file_put_contents("$dir/runtime.json", json_encode(['version' => '8.3.14', 'extensions' => ['core', 'openssl'], 'kind' => 'static', 'target' => 'x86_64-linux']));
    @mkdir(dirname(Runtimes::UserConfig()), 0777, true);
    file_put_contents(Runtimes::UserConfig(), json_encode(['default' => 'php', 'runtimes' => ['php' => ['php' => PHP_BINARY]]]));
    $list = Runtimes::List();
    same('php-8.3.14-static', $list['bundling'][0]['name'] ?? null);
    same('static', $list['bundling'][0]['kind']);
    same(true, $list['system'][0]['default'] ?? null);
    same(PHP_VERSION, $list['system'][0]['version']);
    // The PHP for building when none is on the PATH: the configured default, else a registered one, else a stored
    // runtime's own (one for this machine).
    same(PHP_BINARY, Runtimes::DefaultPhp());
    file_put_contents(Runtimes::UserConfig(), json_encode(['default' => 'gone', 'runtimes' => ['gone' => ['php' => "$tmp/no-such-php"], 'other' => ['php' => PHP_BINARY]]]));
    same(PHP_BINARY, Runtimes::DefaultPhp());
    // An older launcher's `runtime add` stored the path with Windows' verbatim prefix: read as the plain path.
    file_put_contents(Runtimes::UserConfig(), json_encode(['default' => 'php', 'runtimes' => ['php' => ['php' => '\\\\?\\' . PHP_BINARY]]]));
    same(PHP_BINARY, Runtimes::DefaultPhp(), 'a verbatim path in runtimes.json');
    same(PHP_BINARY, Runtimes::List()['system'][0]['php'] ?? null);
    file_put_contents(Runtimes::UserConfig(), '{}');
    file_put_contents("$dir/runtime.json", json_encode(['version' => '8.3.14', 'kind' => 'static', 'target' => 'x86_64-windows']));
    same(null, Runtimes::DefaultPhp(), 'a stored runtime for another machine is not this computer\'s PHP');
    file_put_contents("$dir/runtime.json", json_encode(['version' => '8.3.14', 'kind' => 'static', 'target' => \Phpxe\Desktop\Places::Target()]));
    same("$dir/bin/php", Runtimes::DefaultPhp());
    same([Proc::Which('php') ?? "$dir/bin/php"], Proc::AppPhp(), 'the PATH first, else the runtime');
    file_put_contents(Runtimes::UserConfig(), json_encode(['default' => 'php', 'runtimes' => ['php' => ['php' => PHP_BINARY]]]));
});

linux_test('Runtimes: downloads only from static-php.dev; imports pick the right way in', function () use ($tmp) {
    throws(fn() => Runtimes::DownloadSteps('/x/pd', 'https://evil.test/php-8.3.1-cli-linux-x86_64.tar.gz', $tmp));
    $steps = Runtimes::DownloadSteps('/x/pd', Runtimes::STATIC_PHP . 'php-8.3.14-cli-linux-x86_64.tar.gz', $tmp);
    same(['runtime', 'import'], array_slice($steps[1]['argv'], 1, 2));
    same('php-8.3.14-static', end($steps[1]['argv']));

    // A runtime tarball goes straight to phpxe-desktop; a bare php in a tarball is wrapped first.
    mkdir("$tmp/rt/bin", 0777, true);
    file_put_contents("$tmp/rt/runtime.json", '{"version":"8.3.0"}');
    file_put_contents("$tmp/rt/bin/php", 'x');
    exec('tar -czf ' . escapeshellarg("$tmp/rt.tar.gz") . ' -C ' . escapeshellarg("$tmp/rt") . ' .');
    same(1, count(Runtimes::ImportSteps('/x/pd', "$tmp/rt.tar.gz", '', $tmp)));
    mkdir("$tmp/bare");
    copy(PHP_BINARY, "$tmp/bare/php");
    exec('tar -czf ' . escapeshellarg("$tmp/bare.tar.gz") . ' -C ' . escapeshellarg("$tmp/bare") . ' php');
    $steps = Runtimes::ImportSteps('/x/pd', "$tmp/bare.tar.gz", 'mine', $tmp);
    same(3, count($steps));
    check(str_ends_with($steps[0]['argv'][1], 'bin/fetch-php.php'));
    // A php program that isn't static is packed (with its libraries).
    if (!Runtimes::IsStatic(PHP_BINARY))
        same('pack', Runtimes::ImportSteps('/x/pd', PHP_BINARY, '', $tmp)[0]['argv'][2]);
    throws(fn() => Runtimes::ImportSteps('/x/pd', 'relative.tar.gz', '', $tmp));
    throws(fn() => Runtimes::ImportSteps('/x/pd', "$tmp/rt.tar.gz", 'bad name', $tmp));
});

linux_test('fetch-php.php turns a php in a tarball into a runtime folder', function () use ($tmp) {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/fetch-php.php') . ' ' . escapeshellarg("$tmp/bare.tar.gz") . ' ' . escapeshellarg("$tmp/wrapped") . ' 2>&1', $out, $code);
    same(0, $code, implode("\n", $out));
    $info = json_decode(file_get_contents("$tmp/wrapped/runtime/runtime.json"), true);
    same(PHP_VERSION, $info['version']);
    check(in_array('core', $info['extensions'], true));
    check(is_executable("$tmp/wrapped/runtime/bin/php"));
});

// endregion

// region assistant

/** xe-agent stand-in: answers in order, remembers what it was asked. */
final class FakeAgent
{
    public array $asked = [];

    public function __construct(public array $answers, public string $status = 'allowed')
    {
    }

    public function Status(): string
    {
        return $this->status;
    }

    public function Check(): array
    {
        return ['status' => $this->status];
    }

    public function Ask(string $task, string|array $prompt, array $opts = []): array
    {
        $this->asked[] = ['task' => $task, 'messages' => $prompt, 'opts' => $opts];
        $a = array_shift($this->answers) ?? ['reply' => 'Nothing more.', 'actions' => []];
        return isset($a['stop']) ? $a : ['text' => json_encode($a), 'data' => $a, 'stop' => 'end', 'effort' => 'high', 'agent' => 'Test agent', 'cost_usd' => 0.01];
    }
}

/** An action with every field (the format requires them all), $f over the blanks. */
function act(array $f): array
{
    return $f + ['project' => '', 'path' => '', 'content' => '', 'query' => '', 'name' => '', 'template' => '', 'folder' => '', 'app_id' => '',
        'message' => '', 'files' => [], 'reason' => ''];
}

/** Two apps in a temp folder, in a Store: Notes (a Git repository) and Clock. */
function assistant_world(string $tmp, ?FakeAgent $agent = null): array
{
    $base = "$tmp/ai-" . bin2hex(random_bytes(3));
    foreach (['notes' => 'Notes', 'clock' => 'Clock'] as $dir => $name)
    {
        mkdir("$base/$dir/components", 0777, true);
        mkdir("$base/$dir/pages", 0777, true);
        file_put_contents("$base/$dir/phpxe-desktop.json", json_encode(['id' => "com.example.$dir", 'name' => $name, 'version' => '1.0.0']));
        file_put_contents("$base/$dir/composer.json", '{}');
        file_put_contents("$base/$dir/components/layout.html", "<!DOCTYPE html>\n<title>{title}</title>\n<children />\n");
        file_put_contents("$base/$dir/pages/index.html", "<layout title=\"Home\">\n    <h1>Hello</h1>\n</layout>\n");
    }
    Git::Init("$base/notes");
    Git::SetIdentity("$base/notes", 'Sam Writer', 'sam@example.com');
    Git::Commit("$base/notes", 'First', null);
    $store = new Store("$base/store.sqlite");
    $store->AddProject("$base/notes");
    $store->AddProject("$base/clock");
    $store->Set('new_parent', "$base/new");
    $jobs = new Jobs("$base/jobs");
    return [new Assistant(fn() => $agent, $store, $jobs), $base, $store];
}

test('Assistant: typed commands are understood without the AI, by app name or the current app', function () use ($tmp) {
    [$a, $base] = assistant_world($tmp);
    $notes = "$base/notes";
    $r = $a->Command('run', $notes);
    same('run_app', $r['commands'][0]['type']);
    same($notes, $r['commands'][0]['project']);
    same("$base/clock", $a->Command('Run the clock app', $notes)['commands'][0]['project'], 'by name');
    same("$base/clock", $a->Command('build clock', null)['commands'][0]['project']);
    same('stop_app', $a->Command('stop', $notes)['commands'][0]['type']);
    same('', $a->Command('stop', $notes)['commands'][0]['job'], 'nothing running');
    same('git_push', $a->Command('push', $notes)['proposals'][0]['type'], 'a push waits to be applied');
    same('fetch', $a->Command('fetch', $notes)['commands'][0]['type']);
    same(null, $a->Command('pull', "$base/clock"), 'clock isn\'t a Git repository');
    $c = $a->Command('commit Fix the header', $notes)['proposals'][0];
    same(['git_commit', 'Fix the header', []], [$c['type'], $c['message'], $c['files']]);
    same('components/layout.html', $a->Command('open layout', $notes)['commands'][0]['path'], 'a file by its name');
    same('', $a->Command('open clock', $notes)['commands'][0]['path'], 'an app');
    same(null, $a->Command('run', null), 'no current app');
    same(null, $a->Command('make me a card component for notes', $notes), 'a question');
    same(null, $a->Command('run nonsense', $notes), 'an unknown app');
});

test('Assistant: actions are checked: paths stay inside, files must exist, writes must change something', function () use ($tmp) {
    [$a, $base] = assistant_world($tmp);
    $notes = "$base/notes";
    same(null, $a->Clean(act(['type' => 'read_file', 'path' => '../clock/pages/index.html']), $notes));
    same(null, $a->Clean(act(['type' => 'read_file', 'path' => 'vendor/autoload.php']), $notes));
    same(null, $a->Clean(act(['type' => 'read_file', 'path' => 'nope.html']), $notes));
    same(null, $a->Clean(act(['type' => 'write_file', 'path' => '/etc/passwd', 'content' => 'x']), $notes));
    same(null, $a->Clean(act(['type' => 'write_file', 'path' => 'pages/index.html', 'content' => file_get_contents("$notes/pages/index.html")]), $notes), 'no change');
    same(null, $a->Clean(act(['type' => 'write_file', 'path' => 'icon.png', 'content' => 'x']), $notes), 'not a text file');
    same(null, $a->Clean(act(['type' => 'delete_file', 'path' => 'phpxe-desktop.json']), $notes));
    same(null, $a->Clean(act(['type' => 'shell', 'query' => 'rm -rf /']), $notes), 'unknown types');
    same(null, $a->Clean(act(['type' => 'git_branch', 'name' => 'bad..name']), $notes));
    same(null, $a->Clean(act(['type' => 'git_commit', 'message' => '']), $notes));
    $w = $a->Clean(act(['type' => 'write_file', 'project' => 'Clock', 'path' => 'components/card.html', 'content' => "<div class=\"card\"><children /></div>\n"]), $notes);
    same(["$base/clock", false, 'Create components/card.html in Clock'], [$w['project'], $w['exists'], $w['summary']]);
    $n = $a->Clean(act(['type' => 'new_project', 'name' => 'Groceries List', 'template' => 'todo']), $notes);
    same(["$base/new/groceries-list", 'com.example.grocerieslist', 'todo'], [$n['folder'], $n['app_id'], $n['template']]);
    same(null, $a->Clean(act(['type' => 'new_project', 'name' => 'Notes', 'folder' => $notes]), $notes), 'the folder exists');
    same('hello', $a->Clean(act(['type' => 'new_project', 'name' => 'X', 'template' => 'nope']), null)['template']);
    if (!is_file("$notes/composer.json"))
        file_put_contents("$notes/composer.json", '{}');
    $pk = $a->Clean(act(['type' => 'add_package', 'name' => 'league/commonmark:^2.4', 'query' => 'dev']), $notes);
    same(['league/commonmark:^2.4', true], [$pk['name'], $pk['dev']]);
    same(null, $a->Clean(act(['type' => 'add_package', 'name' => '--no-scripts']), $notes), 'not a package');
    $cl = $a->Clean(act(['type' => 'clone_repo', 'name' => 'acidtumbleweed/phpxe-bulma', 'path' => 'lib/bulma']), $notes);
    same(['https://github.com/acidtumbleweed/phpxe-bulma.git', 'lib/bulma'], [$cl['name'], $cl['path']]);
    same(null, $a->Clean(act(['type' => 'clone_repo', 'name' => 'ext::sh', 'path' => 'lib/x']), $notes), 'not a repository');
    same(null, $a->Clean(act(['type' => 'clone_repo', 'name' => 'a/b', 'path' => 'pages']), $notes), 'the folder exists');
});

test('Assistant: look-ups run here and go back to the agent; changes and commands come back to the page', function () use ($tmp) {
    $agent = new FakeAgent([
        ['reply' => 'Let me look.', 'actions' => [
            act(['type' => 'read_file', 'path' => 'pages/index.html']),
            act(['type' => 'search_code', 'query' => 'children']),
            act(['type' => 'list_components']),
            act(['type' => 'git_status']),
            act(['type' => 'docs', 'name' => 'phpxe', 'query' => 'named slots']),
        ]],
        ['reply' => 'A card component, used on the home page.', 'actions' => [
            act(['type' => 'write_file', 'path' => 'components/card.html', 'content' => "<div class=\"card\"><children /></div>\n", 'reason' => 'Reusable']),
            act(['type' => 'write_file', 'path' => 'pages/index.html', 'content' => "<layout title=\"Home\">\n    <card>Hello</card>\n</layout>\n"]),
            act(['type' => 'run_app']),
            act(['type' => 'read_file', 'path' => 'nope.html']),
        ]],
    ]);
    [$a, $base] = assistant_world($tmp, $agent);
    $notes = "$base/notes";
    $r = $a->Ask('Make a card component and use it on the home page', [['ask' => 'hi', 'reply' => 'Hello!']], $notes, 'pages/index.html', 'editor');
    same('A card component, used on the home page.', $r['reply']);
    same(['write_file', 'write_file'], array_column($r['proposals'], 'type'));
    same([true, false], [$r['proposals'][1]['exists'], $r['proposals'][0]['exists']]);
    same(['run_app'], array_column($r['commands'], 'type'));
    same(5, count($r['looked']));
    same(0.02, $r['cost_usd']);
    same(2, count($agent->asked));
    $first = $agent->asked[0];
    same('dev-assistant', $first['task']);
    same(true, $first['opts']['cache'], 'the long instructions are cached');
    same(Assistant::System(), $first['opts']['system']);
    same(['user', 'assistant', 'user'], array_column($first['messages'], 'role'), 'history first');
    $context = $first['messages'][2]['content'];
    check(str_contains($context, '"open_file":{"path":"pages/index.html"'), 'the open file goes along');
    check(str_contains($context, '"components":["layout = components/layout.html"]'), 'the components');
    check(str_contains($context, '"branch":"main"'), 'Git');
    $results = $agent->asked[1]['messages'][4]['content'];
    check(str_contains($results, '<layout title=\"Home\">'), 'the file it read');
    check(str_contains($results, 'components/layout.html:3: <children />'), 'the search');
    check(str_contains($results, 'Named slots'), 'the docs section');
});

test('Assistant: the agent knows phpxe and phpxe-desktop: the foundation and both READMEs, the same bytes every time', function () {
    $s = Assistant::System();
    check(str_contains($s, 'YOUR FOUNDATION') && str_contains($s, '# How phpxe and phpxe-desktop apps are made'), 'the foundation');
    check(str_contains($s, 'THE phpxe README') && str_contains($s, '## Components by example'), 'phpxe\'s README');
    check(str_contains($s, 'THE phpxe-desktop README') && str_contains($s, '## The OS from JavaScript'), 'phpxe-desktop\'s README');
    same($s, Assistant::System());
    check(!preg_match('/20\d\d-\d\d-\d\d/', substr($s, 0, 8000)), 'no dates in the rules');
    $index = Assistant::Index();
    check(count($index['phpxe']['chapters']) >= 30 && count($index['phpxe-desktop']['chapters']) >= 25, 'both guides');
    foreach ($index as $name => $lib)
        foreach ($lib['chapters'] as $c)
            check(is_file(Assistant::KNOWLEDGE . "/$name/{$c['slug']}.txt"), "$name/{$c['slug']}");
});

test('Assistant: the docs look-up lists chapters, reads one, finds sections, and reads the app\'s own notes', function () use ($tmp) {
    [$a, $base] = assistant_world($tmp);
    $list = $a->Docs('phpxe-desktop', '');
    check(str_starts_with($list['chapters'][0], 'what-is-phpxe-desktop: '), 'chapters');
    check(str_starts_with($a->Docs('phpxe', '', 'phpxe-template-components'), '# '), 'a whole chapter');
    check(isset($a->Docs('phpxe', '', 'nope')['error']));
    check(str_contains($a->Docs('phpxe-desktop', 'protect pack phar'), 'realpath()'), 'search');
    file_put_contents("$base/notes/CLAUDE.md", "# Notes\n\n## Style\n\nTabs, never spaces.\n");
    $docs = $a->Clean(act(['type' => 'docs', 'name' => 'app']), "$base/notes");
    check(str_contains($a->Read($docs), 'Tabs, never spaces.'));
});

test('Assistant: xe-agent missing, waiting or refusing: clear messages; a cut-short answer says so', function () use ($tmp) {
    [$a] = assistant_world($tmp, null);
    same(false, $a->State()['running']);
    throws(fn() => $a->Ask('hello'), 'xe-agent');
    [$a] = assistant_world($tmp, new FakeAgent([], 'pending'));
    same('pending', $a->State()['status']);
    [$a, $base] = assistant_world($tmp, new FakeAgent([['stop' => 'max_tokens', 'data' => null]]));
    try
    {
        $a->Ask('Write everything', [], "$base/notes");
        throw new RuntimeException('it should have refused');
    }
    catch (AiError $e)
    {
        check(str_contains($e->getMessage(), 'cut short'));
    }
    throws(fn() => $a->Ask('   '), 'Say what');
});

echo "\n$passed passed" . ($failed ? ', ' . count($failed) . ' failed: ' . implode(', ', $failed) : '') . ($skipped ? ", $skipped left out on Windows" : '') . "\n";
exit($failed ? 1 : 0);
