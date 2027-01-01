<?php

/*
 * xe-developer's front controller: every request that isn't a file in public/ comes here.
 *
 *   GET  /            Setup (phpxe-desktop, PHP, Composer, Git) and your apps
 *   GET  /new         a new app (Hello, To-do, xepress)
 *   GET  /project     one app (?p=<folder>): run, build, doctor, packages, plugins, jobs
 *   GET  /edit        its files in the editor (?p=<folder>&f=<file>)
 *   GET  /api/…       tool status, jobs, files, plugins     POST /api/…  everything that changes something
 *
 * Every POST must carry the X-Xe-Developer header (a page elsewhere can't send it without asking first), and only
 * requests to 127.0.0.1/localhost are answered: this app runs programs. Every ?p= must be one of your apps.
 */

use Acidtumbleweed\Phpxe\Assembly\AssemblyLoader;
use Acidtumbleweed\Phpxe\Assembly\Pipeline\Import\PhpImporter;
use Phpxe\Desktop\Desktop;
use Phpxe\Desktop\Places;
use XeDeveloper\Activity;
use XeDeveloper\AiError;
use XeDeveloper\Assistant;
use XeDeveloper\ConflictException;
use XeDeveloper\Git;
use XeDeveloper\Marketplace;
use XeDeveloper\Runtimes;
use XeDeveloper\Signing;
use XeDeveloper\GitHub;
use XeDeveloper\Installs;
use XeDeveloper\Terminals;
use XeDeveloper\Deploy;
use XeDeveloper\Jobs;
use XeDeveloper\Paths;
use XeDeveloper\Plugins;
use XeDeveloper\Projects;
use XeDeveloper\Proc;
use XeDeveloper\Store;
use XeDeveloper\Tool;

require __DIR__ . '/../vendor/autoload.php';

$desktop = Desktop::IsDesktop();
$dataDir = $desktop ? Desktop::DataDir() : (getenv('XEDEV_DATA') ?: __DIR__ . '/../storage/data');
@mkdir($dataDir, 0775, true);

$store = new Store("$dataDir/xe-developer.sqlite");
$jobs = new Jobs("$dataDir/jobs");
$tool = new Tool($store);
$terms = new Terminals("$dataDir/terms");
$market = new Marketplace($store, "$dataDir/cache");
$activity = new Activity($store, "$dataDir/cache");
// Long waits for terminal output need a server answering several requests at once (phpxe-desktop's workers, or
// PHP_CLI_SERVER_WORKERS with php -S); one that answers one at a time gets quick answers instead.
$longPoll = $desktop || (int)getenv('PHP_CLI_SERVER_WORKERS') > 1 || getenv('XEDEV_LONG_POLL') === '1';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

function json_out(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function fail(string $message, int $status = 400): never
{
    json_out(['error' => $message], $status);
}

function body(): array
{
    $data = json_decode((string)file_get_contents('php://input'), true);
    return is_array($data) ? $data : [];
}

function page(string $name, array $vars): never
{
    header('Cache-Control: no-store');
    $ctx = (new AssemblyLoader(__DIR__ . '/../build', new PhpImporter()))->Context($name);
    foreach ($vars as $k => $v)
        $ctx->Set($k, $v);
    $ctx->Execute();
    exit;
}

function link_to(string $route, array $query = []): string
{
    return $query ? $route . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : $route;
}

function home_short(string $path): string
{
    $home = Places::Home();
    return $home !== '' && str_starts_with($path, "$home/") ? '~/' . substr($path, strlen($home) + 1) : $path;
}

function size_text(int $bytes): string
{
    foreach (['B', 'KB', 'MB', 'GB'] as $i => $unit)
        if ($bytes < 1024 ** ($i + 1) || $unit === 'GB')
            return ($i ? round($bytes / 1024 ** $i, 1) : $bytes) . " $unit";
    return "$bytes B";
}

/** One of your apps (?p= / body p), inspected; else a 404. */
function project_at(Store $store, ?string $p): array
{
    $p = $p === null ? '' : rtrim($p, '/');
    $project = $p !== '' && in_array($p, $store->Projects(), true) ? Projects::Inspect($p) : null;
    if ($project === null)
    {
        if (str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/api/'))
            fail('That app isn\'t in your list (or its folder is gone).', 404);
        header('Location: /');
        exit;
    }
    return $project;
}

/** The sidebar: your apps (missing folders marked). */
/**
 * The sidebar: the pages, then your apps in groups (desktop apps, websites, phpxe sources; folders that are gone last),
 * each group A–Z so a name stays where you saw it.
 */
function sidebar(Store $store, ?string $active, string $page): array
{
    $groups = ['apps' => [], 'sites' => [], 'sources' => [], 'missing' => []];
    foreach ($store->Projects() as $p)
    {
        $info = Projects::Inspect($p);
        $kind = $info === null ? 'missing' : (!empty($info['source']) ? 'source' : (!empty($info['console']) ? 'console' : (!empty($info['site']) && $info['kind'] !== 'xepress' ? 'site' : $info['kind'])));
        $group = match (true)
        {
            $info === null => 'missing',
            !empty($info['source']) => 'sources',
            !empty($info['site']) => 'sites',
            default => 'apps',
        };
        $name = (string)($info['name'] ?? basename($p));
        $groups[$group][] = [
            'path' => $p,
            // a Composer name like vendor/app reads as its last part
            'name' => str_contains($name, '/') ? substr(strrchr($name, '/'), 1) : $name,
            'detail' => home_short($p),
            'url' => link_to('/project', ['p' => $p]),
            'kind' => $kind,
            'missing' => $info === null,
            'active' => $p === $active,
        ];
    }
    $titles = ['apps' => 'Apps', 'sites' => 'Sites', 'sources' => 'phpxe sources', 'missing' => 'Folders not found'];
    $out = [];
    $all = [];
    foreach ($groups as $key => $apps)
    {
        if (!$apps)
            continue;
        usort($apps, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
        $out[] = ['key' => $key, 'title' => $titles[$key], 'count' => count($apps), 'apps' => $apps, 'open' => true];
        array_push($all, ...$apps);
    }
    return ['apps' => $all, 'groups' => $out, 'many' => count($all) > 8, 'home' => $page === 'home', 'new' => $page === 'new', 'github' => $page === 'github', 'activity' => $page === 'activity', 'plugins' => $page === 'plugins', 'runtimes' => $page === 'runtimes'];
}

function project_view(array $project): array
{
    return [
        'path' => $project['path'],
        'short' => home_short($project['path']),
        'name' => $project['name'],
        'id' => $project['id'],
        'version' => $project['version'],
        'description' => $project['description'],
        'kind' => $project['kind'],
        'isXepress' => $project['kind'] === 'xepress',
        'site' => !empty($project['site']),
        'docroot' => (string)($project['docroot'] ?? ''),
        'router' => (string)($project['router'] ?? ''),
        'suggestId' => 'com.example.' . str_replace('-', '', Projects::Slug($project['name'])),
        'source' => !empty($project['source']),
        'about' => (string)($project['about'] ?? ''),
        'console' => $project['console'],
        'command' => $project['command'],
        'installed' => $project['installed'],
        'problem' => (string)$project['problem'],
        'icon' => $project['icon'] ? link_to('/icon', ['p' => $project['path']]) : '',
        'url' => link_to('/project', ['p' => $project['path']]),
        'editUrl' => link_to('/edit', ['p' => $project['path']]),
        'built' => $project['built'] ? $project['built'] + ['sizeText' => size_text($project['built']['size']), 'when' => date('j M Y, H:i', $project['built']['time'])] : null,
        // The release files a desktop app lacks (the page offers to add them).
        'releaseMissing' => $missing = empty($project['site']) && empty($project['source']) ? Projects::ReleaseFilesMissing($project['path']) : [],
        'releaseMissingCount' => count($missing),
        'releaseMissingText' => implode(', ', $missing),
        // The web side (phpxe-web.json): the same pages as a website, served by 🌐 Serve.
        'web' => ($project['web'] ?? null) !== null,
        'webProblem' => (string)($project['web']['problem'] ?? ''),
        'webDocroot' => (string)($project['web']['docroot'] ?? ''),
        'webEntry' => (string)($project['web']['entry'] ?? ''),
        'webSetup' => !empty($project['web']['setup']),
        'webLocal' => !empty($project['web']['local']),
        'webCommands' => array_map(fn($label, $cmd) => ['label' => $label, 'command' => $cmd], array_keys($project['web']['commands'] ?? []), array_values($project['web']['commands'] ?? [])),
        'serves' => !empty($project['site']) || ($project['web'] ?? null) !== null,
    ];
}

/** How the app stands installed on this computer, for the Overview's card (null = not a desktop app). */
function install_view(?array $state): ?array
{
    if ($state === null)
        return null;
    $by = ['here' => 'from this folder', 'market' => 'from xe-market', 'other' => 'by hand (not from here)'][$state['by'] ?? ''] ?? '';
    return $state + [
        'byText' => $by,
        'oursWhen' => $state['ours'] ? date('j M Y, H:i', (int)$state['ours']['at']) . (($state['ours']['commit'] ?? '') !== '' ? ', commit ' . substr($state['ours']['commit'], 0, 7) : '') : '',
        'changesText' => implode('; ', $state['changes']),
        'canInstall' => in_array('install', $state['can'], true),
        'canUpdate' => in_array('update', $state['can'], true),
        'market' => $state['by'] === 'market',
        'console' => $state['kind'] === 'console',
    ];
}

/** Where a project's web side answers (an app with phpxe-web.json), '' for the rest. */
function web_url(Store $store, array $project): string
{
    return ($project['web'] ?? null) !== null ? Projects::WebUrl($project, Projects::SitePort($project['path'], Projects::Options($store, $project['path'])['run'])) : '';
}

try
{
    // region guards

    $host = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    if (!in_array($host, ['127.0.0.1', 'localhost', '[::1]', ''], true))
    {
        http_response_code(403);
        exit('xe-developer only answers on this computer.');
    }
    if ($method === 'POST' && ($_SERVER['HTTP_X_XE_DEVELOPER'] ?? '') !== '1')
        fail('Refused: that didn\'t come from xe-developer.', 403);

    // endregion

    // region pages

    if ($method === 'GET' && $path === '/')
    {
        $status = $tool->Status();
        $apps = [];
        foreach ($store->Projects() as $p)
            if ($info = Projects::Inspect($p))
                $apps[] = project_view($info);
        page('index', [
            'sidebar' => sidebar($store, null, 'home'),
            'tool' => $status + ['short' => $status['path'] ? home_short($status['path']) : ''],
            'requirements' => Tool::Requirements(),
            'windows' => Places::IsWindows(),
            'apps' => $apps,
            'jobs' => $jobs->List(null, 8),
            'desktop' => $desktop,
        ]);
    }

    if ($method === 'GET' && $path === '/new')
    {
        $templates = [];
        foreach (Projects::TEMPLATES as $key => $t)
            $templates[] = $t + ['key' => $key, 'checked' => $key === 'hello'];
        $base = $store->Get('new_parent') ?: Paths::Home() . '/Projects';
        page('new', [
            'sidebar' => sidebar($store, null, 'new'),
            'templates' => $templates,
            'parent' => $base,
            'toolInstalled' => $tool->Path() !== null,
            'desktop' => $desktop,
        ]);
    }

    if ($method === 'GET' && $path === '/activity')
    {
        $account = GitHub::Account($store);
        page('activity', [
            'sidebar' => sidebar($store, null, 'activity'),
            'gh' => !empty($account['installed']),
            'signedIn' => !empty($account['signedIn']),
            'every' => Activity::EVERY,
        ]);
    }

    if ($method === 'GET' && $path === '/github')
    {
        // phpxe and phpxe-desktop themselves: a clone away (or already on your list).
        $sources = [];
        foreach (Projects::SOURCES as $src)
        {
            $local = null;
            foreach ($store->Projects() as $p)
                if (($info = Projects::Inspect($p)) && $info['kind'] === $src['kind'])
                    $local = link_to('/project', ['p' => $p]);
            $sources[] = ['repo' => $src['repo'], 'name' => $src['name'], 'about' => $src['about'], 'local' => $local];
        }
        page('github', [
            'sidebar' => sidebar($store, null, 'github'),
            'sources' => $sources,
            'account' => GitHub::Account($store, true),
            'parent' => $store->Get('new_parent') ?: Paths::Home() . '/Projects',
            'signIn' => GitHub::SIGN_IN,
            'signOut' => GitHub::SIGN_OUT,
            'git' => Git::Available(),
            'home' => Places::Home(),
        ]);
    }

    if ($method === 'GET' && $path === '/project')
    {
        $project = project_at($store, $_GET['p'] ?? null);
        $store->Opened($project['path']);
        // phpxe or phpxe-desktop itself: files, Git, its own tasks and Release (no Run/Build/Plugins).
        if ($project['source'])
            page('source', [
                'sidebar' => sidebar($store, $project['path'], 'project'),
                'project' => project_view($project),
                'tasks' => array_map(fn($id, $t) => ['id' => $id, 'label' => $t['label'], 'title' => $t['title']], array_keys($tasks = Projects::SourceTasks($project)), $tasks),
                'jobs' => $jobs->List($project['path'], 10),
                'desktop' => $desktop,
                'githubName' => basename($project['path']),
            ]);
        $running = $jobs->Running('run', $project['path']);
        page('project', [
            'sidebar' => sidebar($store, $project['path'], 'project'),
            'project' => project_view($project),
            'components' => Projects::Components($project['path']),
            'plugins' => Plugins::Installed($project['path']),
            'manifest' => json_encode($project['manifest'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'running' => $running['id'] ?? '',
            'siteUrl' => !empty($project['site']) ? 'http://127.0.0.1:' . Projects::SitePort($project['path'], Projects::Options($store, $project['path'])['run']) . '/' : '',
            'serving' => ($jobs->Running('serve', $project['path']) ?? [])['id'] ?? '',
            'webUrl' => web_url($store, $project),
            'webFile' => ($project['web'] ?? null) !== null ? (string)file_get_contents($project['path'] . '/' . Projects::WEB_FILE) : '',
            'jobs' => $jobs->List($project['path'], 10),
            'desktop' => $desktop,
            'toolInstalled' => $tool->Path() !== null,
            'githubName' => basename($project['path']),
            'install' => install_view(Installs::State($store, $project)),
        ]);
    }

    if ($method === 'GET' && $path === '/edit')
    {
        $project = project_at($store, $_GET['p'] ?? null);
        $components = Projects::Components($project['path']);
        $pluginComponents = [];
        foreach (Plugins::Installed($project['path']) as $pl)
            foreach ($pl['components'] as $c)
                $pluginComponents[] = ['name' => $c, 'plugin' => $pl['name']];
        page('edit', [
            'project' => project_view($project),
            'running' => ($jobs->Running('run', $project['path']) ?? [])['id'] ?? '',
            'siteUrl' => !empty($project['site']) ? 'http://127.0.0.1:' . Projects::SitePort($project['path'], Projects::Options($store, $project['path'])['run']) . '/' : '',
            'serving' => ($jobs->Running('serve', $project['path']) ?? [])['id'] ?? '',
            'webUrl' => web_url($store, $project),
            'file' => (string)($_GET['f'] ?? ''),
            'hints' => json_encode([
                'components' => array_column($components, 'name'),
                'plugins' => $pluginComponents,
            ], JSON_UNESCAPED_SLASHES),
        ]);
    }

    if ($method === 'GET' && $path === '/icon')
    {
        $project = project_at($store, $_GET['p'] ?? null);
        $file = $project['icon'] ? Projects::Resolve($project['path'], $project['icon']) : null;
        if ($file === null || !is_file($file) || !in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['png', 'svg', 'jpg', 'jpeg', 'webp'], true))
        {
            http_response_code(404);
            exit;
        }
        header('Content-Type: ' . (str_ends_with($file, '.svg') ? 'image/svg+xml' : (mime_content_type($file) ?: 'image/png')));
        header('Cache-Control: no-cache');
        readfile($file);
        exit;
    }

    // endregion

    // region phpxe-desktop and the tools

    if ($method === 'GET' && $path === '/api/tool')
        json_out(['tool' => $tool->Status(!empty($_GET['fresh'])), 'requirements' => Tool::Requirements()]);

    if ($method === 'POST' && $path === '/api/tool/install')
    {
        if ($j = $jobs->Running('tool'))
            json_out(['job' => $j['id']]);
        $steps = $tool->InstallSteps("$dataDir/tmp");
        json_out(['job' => $jobs->Start('Install phpxe-desktop', $steps, ['kind' => 'tool'])]);
    }

    if ($method === 'POST' && $path === '/api/tool/update')
    {
        if ($j = $jobs->Running('tool'))
            json_out(['job' => $j['id']]);
        $steps = $tool->UpdateSteps(!empty(body()['force']));
        json_out(['job' => $jobs->Start('Update phpxe-desktop', $steps, ['kind' => 'tool'])]);
    }

    if ($method === 'POST' && $path === '/api/tool/doctor')
    {
        $b = body();
        $exe = $tool->Path() ?? fail('Install phpxe-desktop first.');
        $project = isset($b['p']) ? project_at($store, $b['p']) : null;
        $argv = $project ? [$exe, 'doctor', $project['path']] : [$exe, 'doctor'];
        json_out(['job' => $jobs->Start($project ? "Doctor: {$project['name']}" : 'Doctor', [['label' => 'phpxe-desktop doctor', 'argv' => $argv]],
            ['kind' => 'doctor', 'project' => $project['path'] ?? null])]);
    }

    // endregion

    // region apps

    if ($method === 'POST' && $path === '/api/projects/add')
    {
        $b = body();
        $p = rtrim((string)($b['path'] ?? ''), '/');
        $real = $p !== '' ? realpath($p) : false;
        if ($real === false || !is_dir($real))
            fail('That folder isn\'t there.');
        if (Projects::Inspect($real) === null || !empty($b['make']))
        {
            // A phpxe site or xepress checkout becomes an app when asked (make = name + id).
            if (!empty($b['make']))
                Projects::MakeDesktop($real, (string)($b['name'] ?? basename($real)), (string)($b['id'] ?? ''));
            else
            {
                $composer = json_decode((string)@file_get_contents("$real/composer.json"), true) ?: [];
                json_out(['error' => 'That folder isn\'t a phpxe-desktop app, a phpxe site (its composer.json requires acidtumbleweed/phpxe) or a checkout of phpxe or phpxe-desktop.',
                    'canMake' => false, 'path' => $real,
                    'suggest' => ['name' => basename($real), 'id' => 'com.example.' . str_replace('-', '', Projects::Slug(basename($real)))]], 400);
            }
        }
        $store->AddProject($real);
        json_out(['ok' => true, 'url' => link_to('/project', ['p' => $real])]);
    }

    // A site becomes a desktop app too: phpxe-desktop.json written for its docroot, front controller and build step.
    if ($method === 'POST' && $path === '/api/projects/make-desktop')
    {
        $b = body();
        $project = project_at($store, $b['p'] ?? null);
        if (empty($project['site']))
            fail('It\'s a desktop app already.');
        Projects::MakeDesktop($project['path'], (string)($b['name'] ?? ''), (string)($b['id'] ?? ''));
        json_out(['ok' => true]);
    }

    // An app readied for releases: the GitHub release workflow, bin/release.sh and the phpxe update workflow it lacks,
    // build.protect "pack" (nothing it has is touched).
    if ($method === 'POST' && $path === '/api/projects/release-files')
    {
        $project = project_at($store, body()['p'] ?? null);
        if (!empty($project['site']) || !empty($project['source']))
            fail('Only a desktop app is released this way.');
        json_out(['ok' => true, 'done' => Projects::AddReleaseFiles($project['path'])]);
    }

    if ($method === 'POST' && $path === '/api/projects/remove')
    {
        $store->RemoveProject(rtrim((string)(body()['path'] ?? ''), '/'));
        json_out(['ok' => true]);
    }

    if ($method === 'POST' && $path === '/api/projects/new')
    {
        $b = body();
        $folder = Paths::Clean((string)($b['folder'] ?? ''));
        $steps = Projects::NewSteps((string)($b['template'] ?? ''), $folder, (string)($b['name'] ?? ''), (string)($b['id'] ?? ''), $tool->Path(), $tool->Path() !== null ? $tool->Version() : null);
        $store->Set('new_parent', dirname($folder));
        $title = (in_array((string)($b['template'] ?? ''), Projects::SITE_TEMPLATES, true) ? 'New site: ' : 'New app: ') . trim((string)$b['name']);
        json_out(['job' => $jobs->Start($title, $steps, ['kind' => 'new', 'then' => ['add_project' => $folder]])]);
    }

    // A Composer package added to an app (Composer panel, the assistant's add_package).
    if ($method === 'POST' && $path === '/api/projects/require')
    {
        $b = body();
        $project = project_at($store, $b['p'] ?? null);
        if ($jobs->Running('composer', $project['path']))
            fail('Composer is already busy with this app.');
        $steps = Projects::RequireSteps($project, (string)($b['package'] ?? ''), !empty($b['dev']));
        json_out(['job' => $jobs->Start("Add {$b['package']} to {$project['name']}", $steps, ['kind' => 'composer', 'project' => $project['path']])]);
    }

    // A Git repository cloned into a new folder of an app (the assistant's clone_repo).
    if ($method === 'POST' && $path === '/api/projects/clone-into')
    {
        $b = body();
        $project = project_at($store, $b['p'] ?? null);
        $steps = Projects::CloneIntoSteps($project['path'], (string)($b['repo'] ?? ''), (string)($b['path'] ?? ''), trim((string)($b['ref'] ?? '')));
        json_out(['job' => $jobs->Start('Clone ' . trim((string)$b['repo']) . ' into ' . $project['name'], $steps, ['kind' => 'clone', 'project' => $project['path']], Git::ENV + ['GH_PROMPT_DISABLED' => '1'])]);
    }

    // The web side of an app (phpxe-web.json): PHP's own server on it, as for a site, beside the desktop app's Run;
    // the first time, its setup commands. Answers url + show like a site's Serve.
    if ($method === 'POST' && $path === '/api/projects/serve')
    {
        $project = project_at($store, body()['p'] ?? null);
        $root = $project['path'];
        $web = $project['web'] ?? null;
        if ($web === null)
            fail("{$project['name']} has no web side: no " . Projects::WEB_FILE . ' beside its phpxe-desktop.json.');
        if ($web['problem'] !== null)
            fail($web['problem']);
        $runOptions = Projects::Options($store, $root)['run'];
        $port = Projects::SitePort($root, $runOptions);
        $url = Projects::WebUrl($project, $port);
        if ($j = $jobs->Running('serve', $root))
            json_out(['job' => $j['id'], 'already' => true, 'url' => $url, 'show' => $runOptions['show']]);
        if (!$project['installed'])
            fail($project['prepare'] !== null ? "Make its app folder first: Prepare runs {$project['prepare']}." : 'Install its packages first (composer install).');
        $steps = [
            ...array_values(array_filter([Projects::PrepareStep($project)])),
            ...Plugins::BuildSteps($project, Projects::WebBuildCommands($project)),
            ...Projects::WebSetupSteps($project, $port),
            ['label' => "php -S 127.0.0.1:$port -t {$web['docroot']}" . ($web['entry'] !== null ? " {$web['entry']}" : '') . " (open $url)", 'argv' => Projects::WebArgv($project, $port), 'cwd' => $project['app']],
        ];
        json_out(['job' => $jobs->Start("Serve {$project['name']} (web)", $steps, ['kind' => 'serve', 'project' => $root], Projects::WebEnv($project, $port)), 'url' => $url, 'show' => $runOptions['show']]);
    }
    if ($method === 'POST' && $path === '/api/projects/web-command')
    {
        // One of the web side's own commands (an admin's: an invite code, a setting), run as Serve runs things: in the app
        // folder, with the web side's environment, after its setup if that hasn't happened yet. Its output is the job's log.
        $b = body();
        $project = project_at($store, $b['p'] ?? null);
        $root = $project['path'];
        $web = $project['web'] ?? null;
        if ($web === null)
            fail("{$project['name']} has no web side: no " . Projects::WEB_FILE . ' beside its phpxe-desktop.json.');
        if ($web['problem'] !== null)
            fail($web['problem']);
        $label = (string)($b['label'] ?? '');
        if (!isset($web['commands'][$label]))
            fail("The web side has no command \"$label\".");
        if (!$project['installed'])
            fail($project['prepare'] !== null ? "Make its app folder first: Prepare runs {$project['prepare']}." : 'Install its packages first (composer install).');
        if ($jobs->Running('web-command', $root))
            fail('One of its commands is still running: wait for it to finish.');
        $port = Projects::SitePort($root, Projects::Options($store, $root)['run']);
        $steps = [...Projects::WebSetupSteps($project, $port), Projects::WebCommandStep($project, $port, $label)];
        json_out(['job' => $jobs->Start("{$project['name']}: $label", $steps, ['kind' => 'web-command', 'project' => $root], Projects::WebEnv($project, $port))]);
    }

    if ($method === 'POST' && in_array($path, ['/api/projects/run', '/api/projects/build', '/api/projects/install', '/api/projects/update-packages'], true))
    {
        $project = project_at($store, body()['p'] ?? null);
        $root = $project['path'];
        $kind = substr($path, strlen('/api/projects/'));
        if ($project['source'] && in_array($kind, ['run', 'build'], true))
            fail("{$project['name']} isn't an app: use its tasks.");
        if ($kind === 'run' && !empty($project['site']))
        {
            $runOptions = Projects::Options($store, $root)['run'];
            $port = Projects::SitePort($root, $runOptions);
            $url = "http://127.0.0.1:$port/";
            if ($j = $jobs->Running('run', $root))
                json_out(['job' => $j['id'], 'already' => true, 'url' => $url, 'show' => $runOptions['show']]);
            if (!$project['installed'])
                fail('Install its packages first (composer install).');
            // Its templates are compiled first; then PHP's own server runs until Stop (xepress: clean addresses on).
            $steps = [...Plugins::BuildSteps($project), ['label' => 'php -S 127.0.0.1:' . $port . " (open $url)", 'argv' => Projects::SiteArgv($project, $port), 'cwd' => $root]];
            json_out(['job' => $jobs->Start("Serve {$project['name']}", $steps, ['kind' => 'run', 'project' => $root], $project['kind'] === 'xepress' ? ['PHPXE_REWRITE' => '1'] : []), 'url' => $url, 'show' => $runOptions['show']]);
        }
        if ($kind === 'build' && !empty($project['site']))
            fail('A website isn\'t built into one file: upload it to a web server, or make it a desktop app first (Overview).');
        if ($kind === 'run')
        {
            if ($j = $jobs->Running('run', $root))
                json_out(['job' => $j['id'], 'already' => true]);
            $exe = $tool->Path() ?? fail('Install phpxe-desktop first (Setup).');
            if (!$project['installed'])
                fail($project['prepare'] !== null ? "Make its app folder first: Prepare runs {$project['prepare']}." : 'Install its packages first (composer install).');
            $argv = Projects::RunArgv($exe, $project['app'], Projects::Options($store, $root)['run'], $project['console']);
            // A console app runs in a terminal (its input, output and exit code are the terminal's): the page types
            // this line into a new one, which starts in the app's folder.
            if ($project['console'])
                json_out(['terminal' => Projects::ShellLine(Projects::RunArgv(Proc::Which('phpxe-desktop') === $exe ? 'phpxe-desktop' : $exe, '.', Projects::Options($store, $root)['run'], true)), 'title' => $project['name']]);
            // A prepared project runs what its script made from the files as they are now.
            $steps = array_values(array_filter([Projects::PrepareStep($project), ['label' => 'phpxe-desktop ' . implode(' ', array_slice($argv, 1)), 'argv' => $argv]]));
            json_out(['job' => $jobs->Start("Run {$project['name']}", $steps, ['kind' => 'run', 'project' => $root])]);
        }
        if ($j = $jobs->Running('build', $root) ?? $jobs->Running('composer', $root))
            fail('Wait for the job that\'s running in this app to finish.');
        if ($kind === 'build')
        {
            $exe = $tool->Path() ?? fail('Install phpxe-desktop first (Setup).');
            $o = Projects::Options($store, $root)['build'];
            if (($o['protect'] !== '' || $o['sign']) && !Signing::Supported($tool->Version($exe)))
                fail('Protect and Sign need phpxe-desktop ' . Signing::SINCE . ' or newer (Setup can update it), or turn them off in Build options.');
            if ($o['sign'] && !Signing::Info()['exists'])
                fail('There\'s no signing key yet: make one in Build options.');
            if (!$project['installed'] && $project['prepare'] !== null)
                fail("Make its app folder first: Prepare runs {$project['prepare']}.");
            $argv = Projects::BuildArgv($exe, $root, $o, $project);
            $steps = array_values(array_filter([Projects::PrepareStep($project), ['label' => 'phpxe-desktop ' . implode(' ', array_slice($argv, 1)), 'argv' => $argv]]));
            $meta = ['kind' => 'build', 'project' => $root];
            if ($o['install'])
            {
                // "Install it afterwards": the same rules as the Overview's Install/Update, recorded the same way.
                $state = Installs::State($store, $project) ?? fail('Only a desktop app is installed.');
                $how = $state['installed'] ? 'update' : 'install';
                if (($why = Installs::Refusal($state, $how)) !== null)
                    fail($why . ' (Build options: untick "Install it afterwards".)');
                $steps[] = Installs::InstallStep($project, $o);
                $meta['then'] = ['install' => Installs::Then($project, $how)];
            }
            json_out(['job' => $jobs->Start("Build {$project['name']}", $steps, $meta)]);
        }
        if (Proc::Which('composer') === null)
            fail('Composer isn\'t installed (see Setup).');
        // A prepared project has no composer.json of its own: its script makes the app folder and installs its packages.
        if ($step = Projects::PrepareStep($project))
            json_out(['job' => $jobs->Start('Prepare ' . $project['name'], [$step, ...Plugins::BuildSteps($project)], ['kind' => 'composer', 'project' => $root])]);
        $argv = $kind === 'install' ? ['composer', 'install', '--no-progress'] : ['composer', 'update', '--no-progress'];
        json_out(['job' => $jobs->Start(($kind === 'install' ? 'Install packages: ' : 'Update packages: ') . $project['name'],
            [['label' => implode(' ', $argv), 'argv' => $argv, 'cwd' => $root], ...Plugins::BuildSteps($project)], ['kind' => 'composer', 'project' => $root])]);
    }

    // The app installed on this computer from its folder, as xe-market would install it: build, then `--install`
    // (update = over the old one, data kept; reinstall = the old one purged first); or uninstalled. Refused for an
    // app xe-market installed (its updates come from there) and for one installed for everyone.
    if ($method === 'POST' && $path === '/api/projects/install-app')
    {
        $b = body();
        $project = project_at($store, $b['p'] ?? null);
        $how = (string)($b['how'] ?? '');
        $state = Installs::State($store, $project) ?? fail('Only a desktop app is installed this way: a website is uploaded to a web server.');
        if (($why = Installs::Refusal($state, $how)) !== null)
            fail($why);
        if ($jobs->Running('build', $project['path']) ?? $jobs->Running('composer', $project['path']))
            fail('Wait for the job that\'s running in this app to finish.');
        $then = ['install' => Installs::Then($project, $how)];
        if ($how === 'uninstall')
            json_out(['job' => $jobs->Start("Uninstall {$project['name']}", [Installs::UninstallStep($state, false)], ['kind' => 'build', 'project' => $project['path'], 'then' => $then])]);
        $exe = $tool->Path() ?? fail('Install phpxe-desktop first (Setup).');
        $o = Projects::Options($store, $project['path'])['build'];
        if (($o['protect'] !== '' || $o['sign']) && !Signing::Supported($tool->Version($exe)))
            fail('Protect and Sign need phpxe-desktop ' . Signing::SINCE . ' or newer (Setup can update it), or turn them off in Build options.');
        if ($o['sign'] && !Signing::Info()['exists'])
            fail('There\'s no signing key yet: make one in Build options.');
        if (!$project['installed'])
            fail($project['prepare'] !== null ? "Make its app folder first: Prepare runs {$project['prepare']}." : 'Install its packages first (composer install).');
        $argv = Projects::BuildArgv($exe, $project['path'], $o, $project);
        $steps = array_values(array_filter([
            Projects::PrepareStep($project),
            ['label' => 'phpxe-desktop ' . implode(' ', array_slice($argv, 1)), 'argv' => $argv],
            $how === 'reinstall' ? Installs::UninstallStep($state, true) : null,
            Installs::InstallStep($project, $o),
        ]));
        $titles = ['install' => 'Install', 'update' => 'Update', 'reinstall' => 'Reinstall'];
        json_out(['job' => $jobs->Start("{$titles[$how]} {$project['name']}", $steps, ['kind' => 'build', 'project' => $project['path'], 'then' => $then])]);
    }

    // phpxe / phpxe-desktop: one of `Projects::SourceTasks` as a job.
    if ($method === 'POST' && $path === '/api/projects/task')
    {
        $b = body();
        $project = project_at($store, $b['p'] ?? null);
        $task = Projects::SourceTasks($project)[(string)($b['task'] ?? '')] ?? fail('There\'s no such task.');
        if ($jobs->Running('task', $project['path']) ?? $jobs->Running('composer', $project['path']))
            fail('Wait for the job that\'s running here to finish.');
        if (Proc::Which($task['steps'][0]['argv'][0]) === null)
            fail($task['steps'][0]['argv'][0] === 'cargo' ? 'Rust isn\'t installed (cargo): see Setup, or rustup.rs.' : 'Composer isn\'t installed (see Setup).');
        json_out(['job' => $jobs->Start("{$project['name']}: {$task['label']}", $task['steps'], ['kind' => 'task', 'project' => $project['path']])]);
    }

    // Does PHP's server for this project's site or web side answer yet? A socket on its port, nothing more: the page
    // asks while Serve starts (a cross-origin fetch can't tell a server that isn't up from one that refuses other origins).
    if ($method === 'GET' && $path === '/api/projects/up')
    {
        $project = project_at($store, $_GET['p'] ?? null);
        $port = Projects::SitePort($project['path'], Projects::Options($store, $project['path'])['run']);
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.3);
        if ($socket)
            fclose($socket);
        json_out(['up' => (bool)$socket, 'port' => $port]);
    }

    if ($method === 'GET' && $path === '/api/projects/options')
    {
        $project = project_at($store, $_GET['p'] ?? null);
        $list = Runtimes::List();
        json_out([
            'options' => Projects::Options($store, $project['path']),
            'manifest' => ['mode' => (string)($project['manifest']['build']['mode'] ?? 'bundled'), 'runtime' => (string)($project['manifest']['build']['runtime'] ?? '')],
            'runtimes' => array_map(fn($r) => ['name' => $r['name'], 'version' => $r['version'], 'kind' => $r['kind']], $list['bundling']),
            'name' => $project['name'],
            'console' => $project['console'],
            'command' => $project['command'],
            'port' => Projects::SitePort($project['path']),
            'docroot' => (string)($project['docroot'] ?? ''),
            'router' => (string)($project['router'] ?? ''),
            'web' => ($project['web'] ?? null) !== null && $project['web']['problem'] === null ? ['docroot' => $project['web']['docroot'], 'entry' => $project['web']['entry'], 'ini' => $project['web']['ini'], 'start' => $project['web']['start']] : null,
            'protect' => (string)($project['manifest']['build']['protect'] ?? 'none'),
            'signing' => Signing::Info() + ['supported' => Signing::Supported($tool->Version()), 'since' => Signing::SINCE],
        ]);
    }

    if ($method === 'POST' && $path === '/api/signing/new')
    {
        $exe = $tool->Path() ?? fail('Install phpxe-desktop first (Setup).');
        if (!Signing::Supported($tool->Version($exe)))
            fail('Signing needs phpxe-desktop ' . Signing::SINCE . ' or newer (Setup can update it).');
        json_out(['ok' => true, 'signing' => Signing::Make($exe)]);
    }

    if ($method === 'POST' && $path === '/api/projects/options')
    {
        $b = body();
        $project = project_at($store, $b['p'] ?? null);
        json_out(['ok' => true, 'options' => Projects::SaveOptions($store, $project, $b)]);
    }

    if ($method === 'POST' && $path === '/api/open-folder')
    {
        $b = body();
        $project = project_at($store, $b['p'] ?? null);
        $target = ($b['what'] ?? '') === 'dist' && is_dir($project['path'] . '/dist') ? $project['path'] . '/dist' : $project['path'];
        if (!$desktop)
            json_out(['ok' => false, 'path' => $target]);
        Desktop::OpenExternal($target);
        json_out(['ok' => true]);
    }

    // xe-deploy releases the app: started with its folder (`xe-deploy <folder>` opens it there).
    if ($method === 'POST' && $path === '/api/deploy')
    {
        $project = project_at($store, body()['p'] ?? null);
        if (Deploy::Find() === null)
            json_out(['error' => 'xe-deploy isn\'t installed: install it from xe-market (or ' . Deploy::MARKET . ').', 'missing' => true], 404);
        if (!Deploy::Open($project['path']))
            fail('xe-deploy couldn\'t be started.');
        json_out(['ok' => true]);
    }

    // endregion

    // region jobs

    if ($method === 'GET' && preg_match('~^/api/jobs/([\w\-]+)$~', $path, $m))
    {
        $job = $jobs->Get($m[1], max(0, (int)($_GET['from'] ?? 0))) ?? fail('No such job.', 404);
        // Once it worked: what it was for (a new app joins your list).
        if ($job['state'] === 'ok' && isset($job['then']['add_project']) && Projects::Inspect($job['then']['add_project']) !== null)
        {
            $real = realpath($job['then']['add_project']);
            if (!in_array($real, $store->Projects(), true))
                $store->AddProject($real);
            $job['url'] = link_to('/project', ['p' => $real]);
        }
        // An install from here that worked is remembered (an uninstall forgotten), so the Overview knows it's ours.
        if ($job['state'] === 'ok' && is_array($job['then']['install'] ?? null))
            Installs::Remember($store, $job['then']['install'], $job['id']);
        unset($job['steps']);
        json_out($job);
    }

    if ($method === 'GET' && $path === '/api/jobs')
        json_out(['jobs' => $jobs->List(isset($_GET['p']) ? project_at($store, $_GET['p'])['path'] : null, 15)]);

    if ($method === 'POST' && $path === '/api/jobs/stop')
        json_out(['ok' => $jobs->Stop((string)(body()['id'] ?? ''))]);

    // endregion

    // region files

    if ($method === 'GET' && $path === '/api/files')
    {
        $project = project_at($store, $_GET['p'] ?? null);
        json_out(['tree' => Projects::Tree($project['path'])]);
    }

    if ($method === 'GET' && $path === '/api/file')
    {
        $project = project_at($store, $_GET['p'] ?? null);
        try { json_out(Projects::Read($project['path'], (string)($_GET['f'] ?? ''))); }
        catch (InvalidArgumentException $e) { fail($e->getMessage(), 404); }
    }

    if ($method === 'POST' && $path === '/api/file')
    {
        $b = body();
        $project = project_at($store, $b['p'] ?? null);
        $f = (string)($b['f'] ?? '');
        try
        {
            $mtime = Projects::Write($project['path'], $f, (string)($b['content'] ?? ''), isset($b['mtime']) ? (int)$b['mtime'] : null);
        }
        catch (ConflictException $e)
        {
            json_out(['error' => $e->getMessage() . ' Reload it, or save again to keep yours.', 'conflict' => true], 409);
        }
        // Templates and config: compile now, so a mistake shows straight away.
        $check = null;
        if (!$project['source'] && preg_match('~\.(html|json)$~', $f) && $f !== 'composer.json' && !str_starts_with($f, 'public/'))
            $check = Projects::Check(Projects::Inspect($project['path']));
        json_out(['ok' => true, 'mtime' => $mtime, 'check' => $check]);
    }

    if ($method === 'POST' && $path === '/api/check')
        json_out(Projects::Check(project_at($store, body()['p'] ?? null)));

    if ($method === 'POST' && in_array($path, ['/api/files/create', '/api/files/rename', '/api/files/delete'], true))
    {
        $b = body();
        $project = project_at($store, $b['p'] ?? null);
        match ($path)
        {
            '/api/files/create' => Projects::Create($project['path'], (string)($b['f'] ?? ''), !empty($b['folder'])),
            '/api/files/rename' => Projects::Rename($project['path'], (string)($b['from'] ?? ''), (string)($b['to'] ?? '')),
            '/api/files/delete' => Projects::Delete($project['path'], (string)($b['f'] ?? '')),
        };
        json_out(['ok' => true, 'tree' => Projects::Tree($project['path'])]);
    }

    // endregion

    // region terminals

    if ($method === 'GET' && $path === '/api/terms')
        json_out(['terms' => $terms->List(isset($_GET['scope']) ? (string)$_GET['scope'] : null), 'shell' => basename(Terminals::Shell()), 'long' => $longPoll]);

    if ($method === 'POST' && $path === '/api/terms')
    {
        $b = body();
        $project = ($b['p'] ?? '') !== '' ? project_at($store, $b['p']) : null;
        $cwd = $project['path'] ?? Places::Home();
        $n = count($terms->List($project['path'] ?? '')) + 1;
        json_out($terms->Start($cwd, basename(Terminals::Shell()) . ($n > 1 ? " $n" : ''), $project['path'] ?? '', (int)($b['cols'] ?? 100), (int)($b['rows'] ?? 30)));
    }

    if (preg_match('~^/api/terms/(t[0-9a-f]+)(?:/(input|resize|close|rename))?$~', $path, $m))
    {
        $id = $m[1];
        $action = $m[2] ?? '';
        if ($method === 'GET' && $action === '')
        {
            $r = $terms->Read($id, max(0, (int)($_GET['from'] ?? 0)), !empty($_GET['wait']) && $longPoll ? 15 : 0);
            $r['data'] = base64_encode($r['data']);
            json_out($r);
        }
        if ($method === 'POST')
        {
            $b = body();
            match ($action)
            {
                'input' => $terms->Write($id, (string)($b['data'] ?? '')),
                'resize' => $terms->Resize($id, (int)($b['cols'] ?? 80), (int)($b['rows'] ?? 24)),
                'close' => $terms->Close($id),
                'rename' => $terms->Rename($id, (string)($b['title'] ?? '')),
                default => fail('Not found', 404),
            };
            json_out(['ok' => true]);
        }
    }

    // endregion

    // region git

    if ($method === 'GET' && $path === '/api/git')
    {
        $project = project_at($store, $_GET['p'] ?? null);
        $status = Git::Available() ? Git::Status($project['path']) : ['repo' => false, 'identity' => ['name' => '', 'email' => '']];
        $status['available'] = Git::Available();
        if ($status['repo'])
        {
            $status['branches'] = Git::Branches($project['path']);
            $status['log'] = Git::Log($project['path']);
        }
        $status['github'] = GitHub::Installed();
        json_out($status);
    }

    // Every app's Git state for the sidebar (no network: as of each one's last fetch).
    if ($method === 'GET' && $path === '/api/git/summary')
    {
        $out = [];
        if (Git::Available())
            foreach ($store->Projects() as $p)
                if (is_dir($p))
                    $out[$p] = Git::Sync($p);
        json_out(['apps' => $out, 'running' => $jobs->Running('git-all') !== null]);
    }

    if ($method === 'POST' && ($path === '/api/git/fetch-all' || $path === '/api/git/pull-all'))
    {
        if (!Git::Available())
            fail('Git isn\'t installed (see Setup).');
        if ($jobs->Running('git-all'))
            fail('Fetch all or Pull all is running already.');
        $names = [];
        foreach ($store->Projects() as $p)
            if (is_dir($p))
            {
                if ($jobs->Running('git', $p))
                    fail('Wait for the Git job that\'s running in ' . basename($p) . ' to finish.');
                $names[$p] = Projects::Inspect($p)['name'] ?? basename($p);
            }
        $pull = $path === '/api/git/pull-all';
        $steps = $pull ? Git::PullAllSteps($names) : Git::FetchAllSteps($names);
        if ($steps === [])
            fail($pull ? 'None of your apps follows a branch on a remote.' : 'None of your apps has a remote to fetch from.');
        json_out(['job' => $jobs->Start($pull ? 'Pull all' : 'Fetch all', $steps, ['kind' => 'git-all'], Git::ENV + ['GH_PROMPT_DISABLED' => '1'])]);
    }

    if ($method === 'GET' && $path === '/api/git/diff')
    {
        $project = project_at($store, $_GET['p'] ?? null);
        json_out(['diff' => Git::Diff($project['path'], (string)($_GET['f'] ?? ''))]);
    }

    if ($method === 'POST' && preg_match('~^/api/git/(commit|switch|branch|delete-branch|discard|discard-all|init|identity|pull|push|fetch|publish)$~', $path, $m))
    {
        $b = body();
        $project = project_at($store, $b['p'] ?? null);
        $root = $project['path'];
        if (!Git::Available())
            fail('Git isn\'t installed (see Setup).');
        if (in_array($m[1], ['pull', 'push', 'fetch', 'publish'], true))
        {
            if ($jobs->Running('git', $root) || $jobs->Running('git-all'))
                fail('Wait for the Git job that\'s running to finish.');
            $steps = match ($m[1])
            {
                'pull' => Git::PullSteps($root),
                'push' => Git::PushSteps($root),
                'fetch' => Git::FetchSteps($root),
                'publish' => GitHub::PublishSteps($root, (string)($b['name'] ?? ''), !empty($b['private'])),
            };
            json_out(['job' => $jobs->Start(ucfirst($m[1]) . ': ' . $project['name'], $steps, ['kind' => 'git', 'project' => $root], Git::ENV + ['GH_PROMPT_DISABLED' => '1'])]);
        }
        $message = match ($m[1])
        {
            'commit' => Git::Commit($root, (string)($b['message'] ?? ''), isset($b['files']) && is_array($b['files']) ? array_values($b['files']) : null),
            'switch' => Git::Switch($root, (string)($b['name'] ?? '')),
            'branch' => Git::Switch($root, (string)($b['name'] ?? ''), true),
            'delete-branch' => Git::DeleteBranch($root, (string)($b['name'] ?? ''), !empty($b['force'])),
            'discard' => (Git::Discard($root, (string)($b['f'] ?? ''), !empty($b['new'])) ?? (empty($b['new']) ? 'Changes thrown away.' : 'Deleted.')),
            'discard-all' => Git::DiscardAll($root, !empty($b['new'])),
            'init' => (Git::Init($root) ?? 'It\'s a Git repository now (branch main).'),
            'identity' => (Git::SetIdentity($root, (string)($b['name'] ?? ''), (string)($b['email'] ?? '')) ?? 'Saved for all your repositories.'),
        };
        json_out(['ok' => true, 'message' => $message]);
    }

    // endregion

    // region assistant

    // xe-agent's state, for the drawer.
    if ($method === 'GET' && $path === '/api/assistant')
    {
        json_out(Assistant::ForApp($dataDir, $store, $jobs)->State());
    }

    // A typed command (understood here, no AI) or a question for the agent. The page carries out `commands` at once
    // and shows `proposals` to apply, through the same endpoints as its buttons.
    if ($method === 'POST' && $path === '/api/assistant')
    {
        $b = body();
        $assistant = Assistant::ForApp($dataDir, $store, $jobs);
        $p = isset($b['p']) && in_array(rtrim((string)$b['p'], '/'), $store->Projects(), true) ? rtrim((string)$b['p'], '/') : null;
        $text = (string)($b['prompt'] ?? '');
        if (empty($b['ask']) && ($local = $assistant->Command($text, $p)) !== null)
            json_out(['reply' => '', 'local' => true] + $local);
        try
        {
            json_out($assistant->Ask($text, is_array($b['history'] ?? null) ? $b['history'] : [], $p, isset($b['f']) ? (string)$b['f'] : null, (string)($b['page'] ?? '')));
        }
        catch (AiError $e)
        {
            json_out(['error' => $e->getMessage(), 'type' => $e->type], $e->status);
        }
    }

    // endregion

    // region github

    if ($method === 'GET' && $path === '/api/github')
        json_out(GitHub::Account($store, !empty($_GET['fresh'])));

    if ($method === 'GET' && $path === '/api/github/repos')
    {
        $repos = GitHub::Repos();
        $local = [];
        foreach ($store->Projects() as $p)
            foreach (Git::IsRepo($p) ? Git::Status($p)['remotes'] : [] as $r)
                if ($r['web'])
                    $local[strtolower(preg_replace('~^https://github\.com/~', '', $r['web']))] = $p;
        foreach ($repos as &$r)
            $r['local'] = $local[strtolower($r['name'])] ?? null;
        unset($r);
        json_out(['repos' => $repos]);
    }

    if ($method === 'POST' && $path === '/api/github/clone')
    {
        $b = body();
        $dest = Paths::Clean((string)($b['folder'] ?? ''));
        $steps = GitHub::CloneSteps((string)($b['repo'] ?? ''), $dest);
        $store->Set('new_parent', dirname($dest));
        json_out(['job' => $jobs->Start('Clone ' . trim((string)$b['repo']), $steps, ['kind' => 'clone', 'then' => ['add_project' => $dest]], Git::ENV + ['GH_PROMPT_DISABLED' => '1'])]);
    }

    // endregion

    // region activity (GitHub across every repository)

    if ($method === 'GET' && $path === '/api/activity')
        json_out($activity->Snapshot());

    if ($method === 'GET' && $path === '/api/activity/jobs')
        json_out(['jobs' => $activity->Jobs((string)($_GET['repo'] ?? ''), (int)($_GET['run'] ?? 0))]);

    if ($method === 'GET' && $path === '/api/activity/log')
        json_out(['log' => $activity->Log((string)($_GET['repo'] ?? ''), (int)($_GET['run'] ?? 0), !empty($_GET['failed']))]);

    if ($method === 'GET' && $path === '/api/activity/workflows')
        json_out($activity->Workflows((string)($_GET['repo'] ?? '')));

    if ($method === 'POST' && $path === '/api/activity/rerun')
    {
        $b = body();
        json_out(['ok' => true, 'message' => $activity->Rerun((string)($b['repo'] ?? ''), (int)($b['run'] ?? 0), !empty($b['failed']))]);
    }

    if ($method === 'POST' && $path === '/api/activity/cancel')
    {
        $b = body();
        json_out(['ok' => true, 'message' => $activity->Cancel((string)($b['repo'] ?? ''), (int)($b['run'] ?? 0))]);
    }

    if ($method === 'POST' && $path === '/api/activity/start')
    {
        $b = body();
        json_out(['ok' => true, 'message' => $activity->Start((string)($b['repo'] ?? ''), (string)($b['workflow'] ?? ''), (string)($b['ref'] ?? ''), is_array($b['inputs'] ?? null) ? $b['inputs'] : [])]);
    }

    if ($method === 'POST' && $path === '/api/activity/merge')
    {
        $b = body();
        json_out(['ok' => true, 'message' => $activity->Merge((string)($b['repo'] ?? ''), (int)($b['number'] ?? 0), (string)($b['method'] ?? 'squash'), !empty($b['delete']))]);
    }

    if ($method === 'POST' && $path === '/api/activity/close')
    {
        $b = body();
        json_out(['ok' => true, 'message' => $activity->Close((string)($b['repo'] ?? ''), (int)($b['number'] ?? 0))]);
    }

    if ($method === 'GET' && $path === '/api/activity/branches')
        json_out($activity->Branches());

    if ($method === 'POST' && $path === '/api/activity/branches/delete')
    {
        $b = body();
        $r = $activity->DeleteBranches(is_array($b['branches'] ?? null) ? $b['branches'] : []);
        $n = count($r['deleted']);
        $message = $n === 0 ? 'Nothing was deleted.' : ($n === 1 ? "Deleted {$r['deleted'][0]['name']}." : "Deleted $n branches.");
        if ($r['failed'])
            $message .= ' ' . count($r['failed']) . ' couldn\'t be: ' . implode('; ', array_map(fn($f) => "{$f['repo']} {$f['name']} ({$f['error']})", array_slice($r['failed'], 0, 3))) . (count($r['failed']) > 3 ? '; …' : '');
        json_out(['ok' => true, 'message' => $message] + $r);
    }

    if ($method === 'POST' && $path === '/api/activity/autodelete')
    {
        $b = body();
        $repos = isset($b['repo']) ? [(string)$b['repo']] : [];
        $r = $activity->SetAutoDelete($repos, !empty($b['on']));
        $bad = array_values(array_filter($r, fn($x) => $x['error'] !== ''));
        $message = count($r) === 1
            ? ($bad ? $bad[0]['error'] : ($r[0]['on'] ? 'GitHub now deletes a merged pull request\'s branch in ' . $r[0]['repo'] . '.' : 'Switched off for ' . $r[0]['repo'] . '.'))
            : (count($r) - count($bad)) . ' of ' . count($r) . ' repositories ' . (!empty($b['on']) ? 'now delete merged branches by themselves.' : 'switched off.') . ($bad ? ' Not ' . implode(', ', array_map(fn($x) => "{$x['repo']} ({$x['error']})", array_slice($bad, 0, 3))) . '.' : '');
        json_out(['ok' => true, 'message' => $message, 'repos' => $r]);
    }

    if ($method === 'POST' && $path === '/api/activity/repos')
    {
        $b = body();
        if (!empty($b['remove']))
            $activity->Remove((string)$b['remove']);
        else
            $activity->Add((string)($b['add'] ?? ''));
        json_out(['ok' => true, 'repos' => $activity->Repos()]);
    }

    // endregion

    // region plugins

    if ($method === 'GET' && $path === '/api/plugins')
    {
        // One app's view of the marketplace: the kinds it can take, every listing of those kinds with what this app
        // has (`have`: version, direct), and plugins it has that no source lists.
        $project = project_at($store, $_GET['p'] ?? null);
        $root = $project['app'] ?? $project['path'];
        $desktop = is_file($project['path'] . '/phpxe-desktop.json');
        $composer = is_file("$root/composer.json");
        $fits = array_values(array_filter(array_keys(Marketplace::KINDS), fn($k) => match ($k)
        {
            'components', 'library' => $composer,
            'service' => $desktop,
            'xepress' => $project['kind'] === 'xepress',
        }));
        $packages = Plugins::Packages($root);
        $services = $desktop ? Plugins::Services($project['path']) : [];
        $components = array_column(Plugins::Installed($root), null, 'name');
        $plugins = [];
        $listed = [];
        foreach ($market->Plugins() as $pl)
        {
            if (!in_array($pl['kind'], $fits, true) || ($pl['kind'] === 'service' && $pl['name'] === $project['id']))
                continue;
            $have = match ($pl['kind'])
            {
                'components', 'library' => isset($packages[$pl['name']]) ? ['version' => $packages[$pl['name']]['version'], 'direct' => $packages[$pl['name']]['direct']] : null,
                'service' => isset($services[$pl['name']]) ? ['version' => $services[$pl['name']], 'direct' => true] : null,
                default => null,
            };
            $plugins[] = $pl + ['have' => $have];
            $listed[$pl['name']] = true;
        }
        foreach ($components as $name => $c)
            if (!isset($listed[$name]))
                $plugins[] = Marketplace::Clean(['name' => $name, 'description' => $c['description'], 'prefix' => $c['prefix'], 'components' => $c['components'], 'homepage' => $c['homepage']])
                    + ['source' => 'This app', 'sourceUrl' => '', 'have' => ['version' => $c['version'], 'direct' => $c['direct']]];
        json_out([
            'plugins' => $plugins,
            'kinds' => array_map(fn($k) => $k[0], Marketplace::KINDS),
            'fits' => $fits,
            'installed' => is_dir("$root/vendor"),
        ]);
    }

    // The marketplace page: every source's plugins, and which of your apps have each.
    if ($method === 'GET' && $path === '/api/market')
    {
        $sources = $market->ReadAll(!empty($_GET['fresh']));
        $plugins = $market->Plugins(false, $sources);
        $apps = [];
        $usedBy = []; // listing key => the apps that have it
        foreach ($store->Projects() as $p)
        {
            $info = Projects::Inspect($p);
            if ($info === null || $info['source'])
                continue;
            $desktop = is_file("$p/phpxe-desktop.json");
            $apps[] = ['path' => $p, 'name' => $info['name'] ?? basename($p), 'installed' => is_dir("$p/vendor"), 'desktop' => $desktop, 'xepress' => ($info['kind'] ?? '') === 'xepress', 'id' => $info['id'] ?? ''];
            foreach (Plugins::Installed($p) as $pl)
                $usedBy["components:{$pl['name']}"][] = ['path' => $p, 'version' => $pl['version'], 'direct' => $pl['direct']];
            $packages = Plugins::Packages($p);
            foreach ($plugins as $pl)
                if ($pl['kind'] === 'library' && isset($packages[$pl['name']]))
                    $usedBy["library:{$pl['name']}"][] = ['path' => $p, 'version' => $packages[$pl['name']]['version'], 'direct' => $packages[$pl['name']]['direct']];
            if ($desktop)
                foreach (Plugins::Services($p) as $id => $range)
                    $usedBy["service:$id"][] = ['path' => $p, 'version' => $range, 'direct' => true];
        }
        // A listed library that's also a phpxe plugin shows its apps once, under the listing's own kind.
        foreach ($plugins as $pl)
            if ($pl['kind'] === 'library' && isset($usedBy["components:{$pl['name']}"]))
            {
                $usedBy["library:{$pl['name']}"] ??= $usedBy["components:{$pl['name']}"];
                unset($usedBy["components:{$pl['name']}"]);
            }
        $listed = array_flip(array_column($plugins, 'key'));
        // Plugins your apps have that no source lists (added by hand) still show.
        foreach ($usedBy as $key => $_)
            if (!isset($listed[$key]) && str_starts_with($key, 'components:'))
                $plugins[] = Marketplace::Clean(['name' => substr($key, 11)]) + ['source' => 'Your apps', 'sourceUrl' => ''];
        foreach ($plugins as &$pl)
            $pl['apps'] = $usedBy[$pl['key']] ?? [];
        unset($pl);
        json_out([
            'plugins' => $plugins,
            'sources' => array_map(fn($s) => ['url' => $s['url'], 'name' => $s['name'], 'description' => $s['description'], 'homepage' => $s['homepage'], 'count' => count($s['plugins']), 'error' => $s['error'], 'copy' => $s['copy'] ?? false, 'at' => $s['at'] ?? 0, 'packagist' => !empty($s['packagist']), 'default' => in_array($s['url'], Marketplace::DEFAULT_SOURCES, true)], $sources),
            'packagist' => $market->PackagistOn(),
            'apps' => $apps,
            'defaults' => $market->Sources() === Marketplace::DEFAULT_SOURCES,
            'kinds' => array_map(fn($k) => $k[0], Marketplace::KINDS),
        ]);
    }

    if ($method === 'POST' && preg_match('~^/api/market/sources/(add|remove|up|down|reset|packagist)$~', $path, $m))
    {
        $b = body();
        $url = (string)($b['url'] ?? '');
        $message = match ($m[1])
        {
            'add' => 'Added: it lists ' . count($market->AddSource($url)['plugins']) . ' plugin(s).',
            'remove' => ($market->RemoveSource($url) ?? 'Removed.'),
            'up' => ($market->MoveSource($url, -1) ?? ''),
            'down' => ($market->MoveSource($url, 1) ?? ''),
            'reset' => ($market->ResetSources() ?? 'Back to the default sources.'),
            'packagist' => ($market->SetPackagist(!empty($b['on'])) ?? ''),
        };
        json_out(['ok' => true, 'message' => $message]);
    }

    if ($method === 'POST' && in_array($path, ['/api/plugins/add', '/api/plugins/remove'], true))
    {
        $b = body();
        $project = project_at($store, $b['p'] ?? null);
        $name = strtolower(trim((string)($b['name'] ?? '')));
        $adding = $path === '/api/plugins/add';
        $kind = (string)($b['kind'] ?? '');
        if ($kind === 'service')
        {
            // A desktop service: a line in the app's phpxe-desktop.json (and its client in lib/), no Composer.
            if ($adding)
            {
                $listed = $market->Find($name, 'service');
                if ($listed === null)
                    fail('No source lists that service.');
                json_out(['ok' => true, 'message' => Plugins::AddService($project['path'], $listed)]);
            }
            Plugins::RemoveService($project['path'], $name);
            json_out(['ok' => true, 'message' => 'It\'s no longer in phpxe-desktop.json\'s requires (a client file in lib/ stays).']);
        }
        if ($kind === 'xepress')
            fail('A xepress plugin is installed from the site itself: Admin → Plugins → Find plugins (add this list as a source there).');
        if (Proc::Which('composer') === null)
            fail('Composer isn\'t installed (see Setup).');
        if ($jobs->Running('composer', $project['path']))
            fail('Wait for the Composer job that\'s running in this app to finish.');
        $dev = true;
        if ($adding && ($listed = $market->Find($name)) !== null)
        {
            // From a marketplace source: its Git repository, version and how it's added come from the list.
            if (trim((string)($b['repository'] ?? '')) === '')
            {
                $b['repository'] = $listed['repository'];
                $b['constraint'] = trim((string)($b['constraint'] ?? '')) ?: $listed['constraint'];
            }
            $dev = $listed['install'] !== 'require';
        }
        $steps = $adding
            ? Plugins::AddSteps($project, $name, $b['repository'] ?? null, $b['constraint'] ?? null, $dev)
            : Plugins::RemoveSteps($project, $name);
        json_out(['job' => $jobs->Start(($adding ? 'Add ' : 'Remove ') . $name . ' · ' . $project['name'], $steps, ['kind' => 'composer', 'project' => $project['path']])]);
    }

    // region php runtimes

    if ($method === 'GET' && $path === '/runtimes')
        page('runtimes', ['sidebar' => sidebar($store, null, 'runtimes'), 'toolInstalled' => $tool->Path() !== null, 'arch' => Runtimes::Arch(), 'staticPage' => Runtimes::STATIC_PHP, 'workflow' => Runtimes::WORKFLOW]);

    if ($method === 'GET' && $path === '/api/runtimes')
    {
        $list = Runtimes::List();
        $builds = $store->Get('static_builds');
        if (!empty($_GET['fresh']) || !is_array($builds) || time() - (int)($builds['at'] ?? 0) > 86400)
        {
            $listing = Tool::Fetch(Runtimes::STATIC_PHP);
            $builds = ['at' => time(), 'list' => $listing === null ? ($builds['list'] ?? []) : Runtimes::StaticBuilds($listing), 'error' => $listing === null ? 'static-php.dev couldn\'t be reached.' : ''];
            $store->Set('static_builds', $builds);
        }
        json_out($list + ['found' => Runtimes::Found($list['system']), 'static' => $builds, 'tool' => $tool->Path() !== null, 'gh' => GitHub::Installed()]);
    }

    if ($method === 'POST' && preg_match('~^/api/runtimes/(detect|pack|fetch|download|import|remove|default|workflow)$~', $path, $m))
    {
        $b = body();
        $exe = $tool->Path() ?? fail('Install phpxe-desktop first (Setup).');
        if ($m[1] === 'default')
        {
            $name = (string)($b['name'] ?? '');
            if (!Runtimes::ValidName($name))
                fail('No such runtime.');
            $r = Proc::Run([$exe, 'runtime', 'default', $name], null, 30);
            $r['code'] === 0 ? json_out(['ok' => true, 'message' => trim($r['out'])]) : fail(trim($r['out']));
        }
        if ($jobs->Running('runtime'))
            fail('Wait for the PHP job that\'s running to finish.');
        $tmp = "$dataDir/tmp";
        @mkdir($tmp, 0777, true);
        [$title, $steps] = match ($m[1])
        {
            'detect' => ['Find this computer\'s PHPs', Runtimes::DetectSteps($exe)],
            'pack' => ['Pack ' . ($b['php'] ?? ''), Runtimes::PackSteps($exe, (string)($b['php'] ?? ''), trim((string)($b['name'] ?? '')))],
            'fetch' => ['Download the official static PHP ' . ($b['minor'] ?? ''), Runtimes::FetchSteps($exe, (string)($b['minor'] ?? ''))],
            'download' => ['Download PHP from static-php.dev', Runtimes::DownloadSteps($exe, (string)($b['url'] ?? ''), $tmp)],
            'import' => ['Import a PHP', Runtimes::ImportSteps($exe, trim((string)($b['source'] ?? '')), trim((string)($b['name'] ?? '')), $tmp)],
            'remove' => ['Remove ' . ($b['name'] ?? ''), Runtimes::RemoveSteps($exe, (string)($b['name'] ?? ''))],
            'workflow' => ['Build static PHPs on GitHub', GitHub::Installed() ? Runtimes::WorkflowSteps() : fail('Install the GitHub CLI and sign in first (GitHub page).')],
        };
        json_out(['job' => $jobs->Start($title, $steps, ['kind' => 'runtime'])]);
    }

    // endregion

    if ($method === 'GET' && $path === '/plugins')
        page('plugins', ['sidebar' => sidebar($store, null, 'plugins')]);

    // endregion

    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
}
catch (InvalidArgumentException $e)
{
    fail($e->getMessage());
}
catch (Throwable $e)
{
    if (str_starts_with($path, '/api/'))
        fail($e->getMessage(), 500);
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Something went wrong: ' . $e->getMessage();
}
