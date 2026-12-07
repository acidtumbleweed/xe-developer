<?php

/**
 * xe-developer's tests: plain PHP, no framework (composer test). Everything runs in a temp folder with HOME and the
 * XDG folders pointed there, so nothing touches your real git config, runtimes or apps.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use XeDeveloper\{Git, GitHub, Jobs, Marketplace, Plugins, Proc, Projects, Runtimes, Signing, Store, Terminals, Tool};

$tmp = sys_get_temp_dir() . '/xd-tests-' . bin2hex(random_bytes(4));
mkdir("$tmp/home", 0777, true);
putenv("HOME=$tmp/home");
putenv("XDG_DATA_HOME=$tmp/home/.local/share");
putenv("XDG_CONFIG_HOME=$tmp/home/.config");
putenv('GIT_CONFIG_NOSYSTEM=1');
register_shutdown_function(function () use ($tmp) {
    if (str_starts_with($tmp, sys_get_temp_dir() . '/xd-tests-'))
        exec('rm -rf ' . escapeshellarg($tmp));
});

$passed = 0;
$failed = [];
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
    symlink('/etc', "$tmp/app/out");
    same(null, Projects::Resolve("$tmp/app", 'out/passwd'), 'a symlink out');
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

    $id = $jobs->Start('Fails', [['label' => 'false', 'argv' => ['false']], ['label' => 'never', 'argv' => ['echo', 'never']]]);
    for ($i = 0; $i < 100 && $jobs->Get($id)['state'] === 'running'; $i++)
        usleep(50000);
    same('failed', $jobs->Get($id)['state']);
    check(!str_contains($jobs->Get($id)['log'], "\nnever"), 'it went on after a failure');
});

test('A terminal is a real shell with a size', function () use ($tmp) {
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

    Git::Switch($root, 'feature', true);
    same('feature', Git::Status($root)['branch']);
    throws(fn() => Git::Switch($root, 'bad..name', true));
    Git::Switch($root, 'main');
    Git::DeleteBranch($root, 'feature');
    same(['main'], array_column(Git::Branches($root), 'name'));
    same(['Only the new page', 'First'], array_column(Git::Log($root), 'subject'));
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

test('GitHub: sources, clone folders and gh\'s messages', function () use ($tmp) {
    check(GitHub::ValidSource('acidtumbleweed/xe-developer'));
    check(GitHub::ValidSource('https://github.com/a/b.git'));
    check(!GitHub::ValidSource('a/b; rm -rf /'));
    throws(fn() => GitHub::CloneSteps('a/b', 'relative/folder'));
    throws(fn() => GitHub::CloneSteps('a/b', "$tmp/app"), 'already has');
    same('Not Found (HTTP 404)', GitHub::Problem("{\"message\":\"Not Found\"}gh: Not Found (HTTP 404)\n"));
    same(['git', 'clone', 'https://example.com/x.git', "$tmp/x"], GitHub::CloneSteps('https://example.com/x.git', "$tmp/x")[0]['argv']);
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

// endregion

// region php runtimes

test('xe-deploy is found where phpxe-desktop installs apps, and started with the app\'s folder', function () use ($tmp) {
    $data = "$tmp/deploy-data";
    putenv("XDG_DATA_HOME=$data");
    try
    {
        $dir = "$data/phpxe-desktop/apps/" . XeDeveloper\Deploy::ID;
        if (XeDeveloper\Proc::Which('xe-deploy') === null)
            same(null, XeDeveloper\Deploy::Find(), 'not installed');
        @mkdir($dir, 0700, true);
        file_put_contents("$dir/xe-deploy", "#!/bin/sh\n");
        chmod("$dir/xe-deploy", 0755);
        file_put_contents("$dir/installed.json", json_encode(['id' => XeDeveloper\Deploy::ID, 'file' => "$dir/xe-deploy"]));
        same("$dir/xe-deploy", XeDeveloper\Deploy::Find());
        $started = null;
        XeDeveloper\Deploy::$starter = function (array $argv) use (&$started) { $started = $argv; return true; };
        check(XeDeveloper\Deploy::Open('/some/app'));
        same(["$dir/xe-deploy", '/some/app'], $started);
    }
    finally
    {
        XeDeveloper\Deploy::$starter = null;
        putenv("XDG_DATA_HOME=$tmp/home/.local/share");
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
});

test('Runtimes: downloads only from static-php.dev; imports pick the right way in', function () use ($tmp) {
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

test('fetch-php.php turns a php in a tarball into a runtime folder', function () use ($tmp) {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/fetch-php.php') . ' ' . escapeshellarg("$tmp/bare.tar.gz") . ' ' . escapeshellarg("$tmp/wrapped") . ' 2>&1', $out, $code);
    same(0, $code, implode("\n", $out));
    $info = json_decode(file_get_contents("$tmp/wrapped/runtime/runtime.json"), true);
    same(PHP_VERSION, $info['version']);
    check(in_array('core', $info['extensions'], true));
    check(is_executable("$tmp/wrapped/runtime/bin/php"));
});

// endregion

echo "\n$passed passed" . ($failed ? ', ' . count($failed) . ' failed: ' . implode(', ', $failed) : '') . "\n";
exit($failed ? 1 : 0);
