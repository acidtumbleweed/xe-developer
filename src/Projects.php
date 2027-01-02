<?php

namespace XeDeveloper;

/**
 * An app folder: what it is (its phpxe-desktop.json), its files (the editor's tree, reading and saving inside the
 * folder only), its components, the build check, and the steps that make a new one.
 */
final class Projects
{
    /** Never shown or edited: dependencies, what builds make, version control. */
    public const SKIP = ['vendor', 'node_modules', '.git', 'build', 'dist', 'storage', '.idea', '.vscode'];
    public const TEXT = ['html', 'htm', 'php', 'phtml', 'js', 'mjs', 'css', 'json', 'md', 'txt', 'sh', 'xml', 'svg',
        'yml', 'yaml', 'ini', 'sql', 'csv', 'gitignore', 'htaccess', 'env', 'lock', 'dist', 'neon', 'toml'];
    public const MAX_FILES = 5000;
    public const MAX_EDIT = 2 * 1024 * 1024;

    public const TEMPLATES = [
        'hello' => ['label' => 'Hello', 'icon' => '👋', 'about' => 'A page and an about page: the smallest app to start from.'],
        'console' => ['label' => 'Command-line app', 'icon' => '⌨️', 'about' => 'Runs in a terminal: arguments in, text out, an exit code. No window (needs phpxe-desktop 0.4.0 or newer).'],
        'todo' => ['label' => 'To-do list', 'icon' => '✅', 'about' => 'The guide\'s to-do app: SQLite, forms, file dialogs and notifications.'],
        'xepress' => ['label' => 'xepress site', 'icon' => '📰', 'about' => 'The xepress CMS as a desktop app: articles, pages, themes and plugins, written on your own computer.'],
        'xepress-site' => ['label' => 'xepress website', 'icon' => '🗞️', 'about' => 'The xepress CMS as a website for a web server (not a desktop app): Serve runs it here, its installer asks for the title and your account, then upload it to any PHP host.'],
        'site' => ['label' => 'phpxe website', 'icon' => '🌐', 'about' => 'A website for any PHP web server (not a desktop app): pages, a layout, a front controller. Runs here with PHP\'s own server.'],
    ];

    /** Templates that make a website, not a desktop app: no id, no phpxe-desktop needed. */
    public const SITE_TEMPLATES = ['site', 'xepress-site'];

    /** phpxe-desktop's first version with console apps (the `console` template, `kind`, `--`, build mode script). */
    public const CONSOLE_SINCE = '0.4.0';

    public const XEPRESS_REPO = 'https://github.com/acidtumbleweed/xepress';

    /**
     * A **prepared** project keeps only its own parts and makes the app from them with a script (xe-journal: xepress
     * pinned by xepress.ref + its theme and content). With no composer.json of its own and an executable PREPARE,
     * that script lays the app out in PREPARED, and that folder is the one with packages, that runs and that builds;
     * the project's own folder stays where it's edited, and every Run, Build, Check and Install prepares it again first.
     */
    public const PREPARE = 'bin/prepare.sh';
    public const PREPARED = 'app';

    /**
     * The ecosystem's own source checkouts (by composer name): worked on here like apps (files, Git, terminal,
     * Release), with their own tasks instead of Run/Build/Plugins. `needs` = a file that must be there too.
     */
    public const SOURCES = [
        'acidtumbleweed/phpxe' => ['kind' => 'phpxe', 'name' => 'phpxe', 'repo' => 'acidtumbleweed/phpxe', 'needs' => 'packages',
            'about' => 'phpxe itself: the template parser, compiler and runtime every app is built with (a Composer library, released by its tags).'],
        'acidtumbleweed/phpxe-desktop' => ['kind' => 'phpxe-desktop', 'name' => 'phpxe-desktop', 'repo' => 'acidtumbleweed/phpxe-desktop', 'needs' => 'launcher/Cargo.toml',
            'about' => 'phpxe-desktop itself: the Rust launcher that runs and builds every app, and its PHP library.'],
    ];

    /** What a folder holds, or null when it's neither an app (phpxe-desktop.json), one of `SOURCES`, nor a phpxe site. */
    public static function Inspect(string $root): ?array
    {
        $root = rtrim($root, '/');
        $file = "$root/phpxe-desktop.json";
        if (!is_file($file))
            return self::InspectSource($root) ?? self::InspectSite($root);
        $manifest = json_decode((string)file_get_contents($file), true);
        $problem = is_array($manifest) ? null : 'phpxe-desktop.json isn\'t valid JSON: ' . json_last_error_msg();
        $manifest = is_array($manifest) ? $manifest : [];
        $prepare = !is_file("$root/composer.json") && is_file("$root/" . self::PREPARE) ? self::PREPARE : null;
        $app = $prepare === null ? $root : "$root/" . self::PREPARED; // the folder phpxe-desktop runs and builds
        $composer = is_file("$app/composer.json") ? (json_decode((string)file_get_contents("$app/composer.json"), true) ?: []) : [];
        $xepress = ($composer['name'] ?? '') === 'acidtumbleweed/xepress';
        $icon = isset($manifest['window']['icon']) && is_file("$root/{$manifest['window']['icon']}") ? $manifest['window']['icon'] : null;
        return [
            'path' => $root,
            'folder' => basename($root),
            'name' => (string)($manifest['name'] ?? basename($root)),
            'id' => (string)($manifest['id'] ?? ''),
            'version' => (string)($manifest['version'] ?? ''),
            'description' => (string)($manifest['description'] ?? ''),
            'kind' => $xepress ? 'xepress' : 'app',
            // phpxe-desktop's "kind": "console": runs in a terminal (no window, no pages).
            'console' => ($manifest['kind'] ?? 'window') === 'console',
            'command' => self::Command($manifest, $root),
            'icon' => $icon,
            'installed' => is_dir("$app/vendor"),
            'phpxe' => is_file("$app/phpxe.json"),
            'app' => $app,
            'prepare' => $prepare,
            'manifest' => $manifest,
            'problem' => $problem,
            'git' => is_dir("$root/.git"),
            'built' => self::Built($root, $manifest),
            'source' => false,
            'web' => self::InspectWeb($root),
        ];
    }

    /**
     * A **site**: a phpxe project for a web server, not a desktop app (no phpxe-desktop.json): its composer.json
     * requires acidtumbleweed/phpxe (or it's xepress), or it has a phpxe.json. Run = PHP's own server on `SitePort`
     * (`SiteArgv`), no Build; it can be made into a desktop app later (`MakeDesktop`).
     */
    public static function InspectSite(string $root): ?array
    {
        $composer = is_file("$root/composer.json") ? json_decode((string)file_get_contents("$root/composer.json"), true) : null;
        $composer = is_array($composer) ? $composer : [];
        $name = (string)($composer['name'] ?? '');
        $xepress = $name === 'acidtumbleweed/xepress';
        $requires = array_merge(array_keys((array)($composer['require'] ?? [])), array_keys((array)($composer['require-dev'] ?? [])));
        if (!$xepress && !in_array('acidtumbleweed/phpxe', $requires, true) && !is_file("$root/phpxe.json"))
            return null;
        $docroot = is_dir("$root/public") ? 'public' : '.';
        $router = is_file("$root/$docroot/index.php") ? ($docroot === '.' ? 'index.php' : "$docroot/index.php") : null;
        return [
            'path' => $root,
            'folder' => basename($root),
            'name' => is_string($composer['extra']['name'] ?? null) && trim($composer['extra']['name']) !== '' ? trim($composer['extra']['name']) // the template's
                : ($xepress ? basename($root) : ($name !== '' && !str_starts_with($name, 'local/') ? $name : basename($root))),
            'id' => $name,
            'version' => (string)($composer['version'] ?? ''),
            'description' => (string)($composer['description'] ?? ''),
            'kind' => $xepress ? 'xepress' : 'site',
            'console' => false,
            'command' => basename($root),
            'icon' => null,
            'installed' => is_dir("$root/vendor"),
            'phpxe' => is_file("$root/phpxe.json"),
            'app' => $root,
            'prepare' => null,
            'manifest' => [],
            'problem' => null,
            'git' => is_dir("$root/.git"),
            'built' => null,
            'source' => false,
            'site' => true,
            'docroot' => $docroot,
            'router' => $router,
            'composerBuild' => isset($composer['scripts']['build']),
            'web' => null,
        ];
    }

    /** The port for a site, or for an app's web side: the one in its Run options, else one of its own (stable per folder, 8100–8899). */
    public static function SitePort(string $root, array $runOptions = []): int
    {
        $port = (int)($runOptions['port'] ?? 0);
        return $port > 0 ? $port : 8100 + crc32($root) % 800;
    }

    /** PHP's own server for a site: php -S 127.0.0.1:<port> -t <docroot> [<router>], run in its folder. */
    public static function SiteArgv(array $project, int $port): array
    {
        $argv = [...Proc::AppPhp(), '-S', "127.0.0.1:$port", '-t', $project['docroot']];
        if ($project['router'] !== null)
            $argv[] = $project['router'];
        return $argv;
    }

    // region the web side of an app (phpxe-web.json)

    /**
     * The file beside phpxe-desktop.json that says how an app's pages are also a website: its docroot, front
     * controller, start path, php.ini settings, environment, one-time setup and build. A file of its own because
     * phpxe-desktop's manifest refuses keys it doesn't know, and because the web side is the tools' business, never
     * the launcher's. Keys as phpxe-desktop.json spells them where they mean the same thing.
     */
    public const WEB_FILE = 'phpxe-web.json';
    /** `{local}`: the folder in the project for this computer's try-out of the web side (a config, data); kept out of Git. */
    public const WEB_LOCAL = '.phpxe-web';
    public const WEB_KEYS = ['docroot', 'entry', 'start', 'php', 'env', 'setup', 'build', 'commands'];
    /** The most commands of its own a web side may offer. */
    public const WEB_COMMANDS_MAX = 12;
    /** Environment names the web side may not set: the launcher's, and the ones that change which programs run. */
    private const WEB_ENV_NEVER = ['PATH', 'HOME', 'LD_PRELOAD', 'LD_LIBRARY_PATH', 'PHP_INI_SCAN_DIR', 'PHPRC', 'SHELL', 'USER'];

    /**
     * An app's web side from phpxe-web.json, else null. Paths are relative to the app folder; `{project}`, `{local}`,
     * `{home}` and `{port}` in env values, setup commands and `makes` are filled in when it's served (`WebFill`).
     * Anything wrong is `problem` (the page says so and Serve refuses), never an exception: the app still shows.
     * @return array{docroot: string, entry: ?string, start: string, version: string, extensions: list<string>, ini: array<string, string>,
     *   env: array<string, string>, setup: list<string>, makes: ?string, build: ?list<string>, commands: array<string, string>, local: bool, problem: ?string}|null
     */
    public static function InspectWeb(string $root): ?array
    {
        $file = "$root/" . self::WEB_FILE;
        if (!is_file($file))
            return null;
        $out = ['docroot' => 'public', 'entry' => null, 'start' => '/', 'version' => '', 'extensions' => [], 'ini' => [], 'env' => [],
            'setup' => [], 'makes' => null, 'build' => null, 'commands' => [], 'local' => false, 'problem' => null];
        try
        {
            $w = json_decode((string)file_get_contents($file), true);
            if (!is_array($w))
                throw new \InvalidArgumentException(self::WEB_FILE . ' isn\'t valid JSON: ' . json_last_error_msg());
            foreach (array_keys($w) as $k)
                if (!in_array($k, self::WEB_KEYS, true))
                    throw new \InvalidArgumentException(self::WEB_FILE . " has a key it doesn't know: \"$k\" (it takes " . implode(', ', self::WEB_KEYS) . ').');
            $unword = fn(string $v) => (string)preg_replace('~\{(project|local|home|port)\}/?~', '', $v);
            $plain = function (string $key, mixed $v, bool $words = false) use ($unword): string {
                if (!is_string($v) || trim($v) === '' || strlen($v) > 500 || str_contains($v, "\0") || str_contains($v, "\n"))
                    throw new \InvalidArgumentException(self::WEB_FILE . ": $key is a path (one line of text).");
                $v = trim($v);
                $bare = $words ? $unword($v) : $v;
                if (Paths::IsAbsolute($bare) || preg_match('~(^|/)\.\.(/|$)~', $bare) || str_contains($bare, '{') || str_contains($bare, '}'))
                    throw new \InvalidArgumentException(self::WEB_FILE . ": $key must be inside the app (a relative path, no ..)" . ($words ? ', or start with {local} or {project}' : '') . '.');
                return rtrim($v, '/') === '' ? '.' : rtrim($v, '/');
            };
            if (array_key_exists('docroot', $w))
                $out['docroot'] = $plain('docroot', $w['docroot']);
            if (!is_dir("$root/{$out['docroot']}"))
                throw new \InvalidArgumentException(self::WEB_FILE . ": the docroot {$out['docroot']}/ isn't there.");
            if (array_key_exists('entry', $w))
            {
                if ($w['entry'] !== null)
                    $out['entry'] = $plain('entry', $w['entry']);
            }
            elseif (is_file("$root/{$out['docroot']}/index.php"))
                $out['entry'] = ($out['docroot'] === '.' ? '' : "{$out['docroot']}/") . 'index.php';
            if ($out['entry'] !== null && !is_file("$root/{$out['entry']}"))
                throw new \InvalidArgumentException(self::WEB_FILE . ": the entry {$out['entry']} isn't there.");
            if (array_key_exists('start', $w))
            {
                if (!is_string($w['start']) || !preg_match('~^/[^\s"\'<>\\\\]{0,199}$~', $w['start']))
                    throw new \InvalidArgumentException(self::WEB_FILE . ': start is a path of the site, like "/" or "/admin".');
                $out['start'] = $w['start'];
            }
            if (array_key_exists('php', $w))
            {
                $php = $w['php'];
                if (!is_array($php))
                    throw new \InvalidArgumentException(self::WEB_FILE . ': php is an object (version, extensions, ini).');
                if (isset($php['version']))
                    $out['version'] = is_string($php['version']) ? trim($php['version']) : throw new \InvalidArgumentException(self::WEB_FILE . ': php.version is a range like ">=8.2".');
                foreach ((array)($php['extensions'] ?? []) as $e)
                    $out['extensions'][] = is_string($e) && preg_match('/^[a-z0-9_]+$/i', $e) ? strtolower($e) : throw new \InvalidArgumentException(self::WEB_FILE . ': php.extensions are names like "sodium".');
                foreach ((array)($php['ini'] ?? []) as $k => $v)
                {
                    if (!is_string($k) || !preg_match('/^[a-z][a-z0-9_.]*$/i', $k) || !is_scalar($v) || strlen((string)$v) > 200 || preg_match('/[\s"\']/', (string)$v))
                        throw new \InvalidArgumentException(self::WEB_FILE . ': php.ini is {"setting": "value"}, like {"memory_limit": "256M"}.');
                    $out['ini'][$k] = is_bool($v) ? ($v ? '1' : '0') : (string)$v;
                }
            }
            foreach ((array)($w['env'] ?? []) as $k => $v)
            {
                if (!is_string($k) || !preg_match('/^[A-Z_][A-Z0-9_]*$/', $k) || str_starts_with($k, 'PHPXE_') || in_array($k, self::WEB_ENV_NEVER, true)
                    || !is_scalar($v) || strlen((string)$v) > 500 || str_contains((string)$v, "\0"))
                    throw new \InvalidArgumentException(self::WEB_FILE . ": env is {\"NAME\": \"value\"}; NAME is upper case, not PHPXE_*, PATH or the loader's.");
                $out['env'][$k] = (string)$v;
            }
            if (array_key_exists('setup', $w))
            {
                $setup = $w['setup'];
                if (!is_array($setup) || !is_array($setup['run'] ?? null) || count($setup['run']) > 20)
                    throw new \InvalidArgumentException(self::WEB_FILE . ': setup is {"run": ["command", …], "makes": "a file"}: commands run once, before the first Serve, unless the file they make is there.');
                foreach ($setup['run'] as $cmd)
                    $out['setup'][] = is_string($cmd) && trim($cmd) !== '' && strlen($cmd) <= 500 && Proc::Split($cmd) !== [] ? trim($cmd) : throw new \InvalidArgumentException(self::WEB_FILE . ': setup.run is a list of commands (text, as you\'d type them).');
                if (isset($setup['makes']))
                    $out['makes'] = $plain('setup.makes', $setup['makes'], true);
                if ($out['setup'] === [] && $out['makes'] !== null)
                    throw new \InvalidArgumentException(self::WEB_FILE . ': setup.makes without commands in setup.run.');
            }
            if (array_key_exists('build', $w))
            {
                if (!is_array($w['build']) || count($w['build']) > 20)
                    throw new \InvalidArgumentException(self::WEB_FILE . ': build is a list of commands run before serving (leave it out for the app\'s own dev.run).');
                $out['build'] = [];
                foreach ($w['build'] as $cmd)
                    $out['build'][] = is_string($cmd) && trim($cmd) !== '' && strlen($cmd) <= 500 && Proc::Split($cmd) !== [] ? trim($cmd) : throw new \InvalidArgumentException(self::WEB_FILE . ': build is a list of commands (text, as you\'d type them).');
            }
            // The web side's own commands: an admin's, by label, as buttons on the app's page.
            if (array_key_exists('commands', $w))
            {
                if (!is_array($w['commands']) || ($w['commands'] !== [] && array_is_list($w['commands'])) || count($w['commands']) > self::WEB_COMMANDS_MAX)
                    throw new \InvalidArgumentException(self::WEB_FILE . ': commands is an object of labelled commands, {"Invite code": "php web/bin/myapp invite"}, at most ' . self::WEB_COMMANDS_MAX . ' of them.');
                foreach ($w['commands'] as $label => $cmd)
                {
                    if (!is_string($label) || trim($label) === '' || strlen($label) > 40 || preg_match('/[\x00-\x1f]/', $label))
                        throw new \InvalidArgumentException(self::WEB_FILE . ': a command\'s label is a few words (up to 40 characters).');
                    if (!is_string($cmd) || trim($cmd) === '' || strlen($cmd) > 500 || Proc::Split($cmd) === [])
                        throw new \InvalidArgumentException(self::WEB_FILE . ": the command \"$label\" is text, as you'd type it.");
                    $out['commands'][trim($label)] = trim($cmd);
                }
            }
            $out['local'] = str_contains(implode("\n", [...$out['env'], ...$out['setup'], (string)$out['makes'], ...$out['commands']]), '{local}');
        }
        catch (\InvalidArgumentException $e)
        {
            $out['problem'] = $e->getMessage();
        }
        return $out;
    }

    /** The words filled into the web side's env values, setup commands and `makes` when it's served. */
    public static function WebFill(array $project, int $port): array
    {
        return [
            '{project}' => $project['app'] ?? $project['path'],
            '{local}' => rtrim($project['path'], '/') . '/' . self::WEB_LOCAL,
            '{home}' => \Phpxe\Desktop\Places::Home(),
            '{port}' => (string)$port,
        ];
    }

    /** Where the web side answers once served. */
    public static function WebUrl(array $project, int $port): string
    {
        return "http://127.0.0.1:$port" . ($project['web']['start'] ?? '/');
    }

    /** php -S 127.0.0.1:<port> -t <docroot> [<entry>] for the web side, with its php.ini settings (-d); run in the app folder. */
    public static function WebArgv(array $project, int $port): array
    {
        $w = $project['web'];
        $argv = Proc::AppPhp();
        foreach ($w['ini'] as $k => $v)
            array_push($argv, '-d', "$k=$v");
        array_push($argv, '-S', "127.0.0.1:$port", '-t', $w['docroot']);
        if ($w['entry'] !== null)
            $argv[] = $w['entry'];
        return $argv;
    }

    /** The environment PHP gets for the web side, words filled in; its own server answers four requests at once like phpxe-desktop's. */
    public static function WebEnv(array $project, int $port): array
    {
        $fill = self::WebFill($project, $port);
        return ['PHP_CLI_SERVER_WORKERS' => '4'] + array_map(fn($v) => strtr($v, $fill), $project['web']['env']);
    }

    /** The web side's build commands as argv lists: its own `build`, else the app's (dev.run). */
    public static function WebBuildCommands(array $project): array
    {
        $build = $project['web']['build'] ?? null;
        return $build === null ? self::BuildCommands($project) : array_map(fn($cmd) => Proc::Split($cmd), $build);
    }

    /**
     * The setup commands as job steps, run in the app folder before the first Serve: none once what they make
     * (`makes`) is there. Makes the {local} folder first when the web side uses it, and keeps it out of Git.
     */
    public static function WebSetupSteps(array $project, int $port): array
    {
        $w = $project['web'];
        $fill = self::WebFill($project, $port);
        if ($w['local'])
            self::WebLocalFolder($project['path']);
        if ($w['makes'] !== null && file_exists(self::WebPath($fill['{project}'], strtr($w['makes'], $fill))))
            return [];
        $steps = [];
        foreach ($w['setup'] as $cmd)
            $steps[] = self::WebStep('Set up', $cmd, $fill);
        return $steps;
    }

    /**
     * One of the web side's own commands (`commands`, by its label) as a job step: run in the app folder with the words
     * filled in, like a setup command. Throws for a label the file doesn't have.
     */
    public static function WebCommandStep(array $project, int $port, string $label): array
    {
        $cmd = $project['web']['commands'][$label] ?? throw new \InvalidArgumentException("The web side has no command \"$label\".");
        return self::WebStep($label, $cmd, self::WebFill($project, $port));
    }

    /** A command of the web side as a job step: `php` = the php on PATH, words filled in, run in the app folder, labelled for the console. */
    private static function WebStep(string $label, string $cmd, array $fill): array
    {
        $argv = array_map(fn($a) => strtr($a, $fill), Proc::Split($cmd));
        if ($argv[0] === 'php')
            array_splice($argv, 0, 1, Proc::AppPhp());
        return ['label' => "$label: " . strtr($cmd, ['{local}' => self::WEB_LOCAL, '{project}' => '.']), 'argv' => $argv, 'cwd' => $fill['{project}']];
    }

    /** A path of the web side as a full path: inside the app unless it's already full (a filled-in {local} or {home}). */
    public static function WebPath(string $app, string $path): string
    {
        return Paths::IsAbsolute($path) ? $path : rtrim($app, '/') . "/$path";
    }

    /** The {local} folder, made (0700: it may hold a server's config), and a line for it in .gitignore when the project is a repository. */
    public static function WebLocalFolder(string $root): string
    {
        $root = rtrim($root, '/');
        $dir = "$root/" . self::WEB_LOCAL;
        if (!is_dir($dir) && !@mkdir($dir, 0700, true))
            throw new \RuntimeException("Couldn't make $dir.");
        if (is_dir("$root/.git") || is_file("$root/.gitignore"))
        {
            $ignore = (string)@file_get_contents("$root/.gitignore");
            if (!preg_match('~^/?' . preg_quote(self::WEB_LOCAL, '~') . '/?\s*$~m', $ignore))
                file_put_contents("$root/.gitignore", ($ignore === '' || str_ends_with($ignore, "\n") ? $ignore : "$ignore\n") . '/' . self::WEB_LOCAL . "/\n");
        }
        return $dir;
    }

    // endregion

    /** A checkout of phpxe or phpxe-desktop (see `SOURCES`), else null. */
    public static function InspectSource(string $root): ?array
    {
        $composer = is_file("$root/composer.json") ? json_decode((string)file_get_contents("$root/composer.json"), true) : null;
        $source = self::SOURCES[is_array($composer) ? (string)($composer['name'] ?? '') : ''] ?? null;
        if ($source === null || !file_exists("$root/{$source['needs']}"))
            return null;
        $version = '';
        $built = null;
        if ($source['kind'] === 'phpxe-desktop')
        {
            if (preg_match('~^\[package\].*?^version\s*=\s*"([^"]+)"~ms', (string)@file_get_contents("$root/launcher/Cargo.toml"), $m))
                $version = $m[1];
            $exe = "$root/launcher/target/release/phpxe-desktop";
            if (is_file($exe))
                $built = ['path' => $exe, 'name' => 'launcher/target/release/phpxe-desktop', 'size' => filesize($exe), 'time' => filemtime($exe)];
        }
        return [
            'path' => $root,
            'folder' => basename($root),
            'name' => $source['name'],
            'id' => $source['repo'],
            'version' => $version,
            'description' => (string)($composer['description'] ?? ''),
            'about' => $source['about'],
            'kind' => $source['kind'],
            'console' => false,
            'command' => $source['name'],
            'icon' => null,
            // phpxe's tests need its packages; phpxe-desktop's PHP library needs none.
            'installed' => $source['kind'] !== 'phpxe' || is_dir("$root/vendor"),
            'phpxe' => false,
            'app' => $root,
            'prepare' => null,
            'manifest' => [],
            'problem' => null,
            'git' => is_dir("$root/.git"),
            'built' => $built,
            'source' => true,
            'web' => null,
        ];
    }

    /**
     * What can be done with a source checkout: [id => [label, title, steps]] (steps = job steps, argv lists).
     * phpxe-desktop's "install" puts the launcher just built in place as the `phpxe-desktop` command (its own `setup`).
     */
    public static function SourceTasks(array $project): array
    {
        $root = $project['path'];
        if ($project['kind'] === 'phpxe')
            return [
                'test' => ['label' => 'composer test', 'title' => 'Its PHPUnit tests', 'steps' => [['label' => 'composer test', 'argv' => ['composer', 'test'], 'cwd' => $root]]],
            ];
        $launcher = "$root/launcher";
        $exe = "$launcher/target/release/phpxe-desktop";
        return [
            'test' => ['label' => 'cargo test', 'title' => 'The launcher\'s unit tests', 'steps' => [['label' => 'cargo test', 'argv' => ['cargo', 'test'], 'cwd' => $launcher]]],
            'build' => ['label' => 'cargo build --release', 'title' => 'Build the launcher: launcher/target/release/phpxe-desktop', 'steps' => [['label' => 'cargo build --release', 'argv' => ['cargo', 'build', '--release'], 'cwd' => $launcher]]],
            'e2e' => ['label' => 'End-to-end tests', 'title' => 'tests/e2e.sh on the release build (needs xvfb-run and dbus-launch)', 'steps' => [
                ['label' => 'cargo build --release', 'argv' => ['cargo', 'build', '--release'], 'cwd' => $launcher],
                ['label' => 'tests/e2e.sh', 'argv' => ['bash', 'tests/e2e.sh', 'launcher/target/release/phpxe-desktop'], 'cwd' => $root]]],
            'install' => ['label' => 'Use this build', 'title' => 'Build it, then install it as your phpxe-desktop command (phpxe-desktop setup): every app here runs and builds with it', 'steps' => [
                ['label' => 'cargo build --release', 'argv' => ['cargo', 'build', '--release'], 'cwd' => $launcher],
                ['label' => 'phpxe-desktop setup', 'argv' => [$exe, 'setup'], 'cwd' => $root]]],
        ];
    }

    /** The command a console app installs as: install.command, else the name in lowercase-with-dashes. */
    public static function Command(array $manifest, string $root): string
    {
        $command = (string)($manifest['install']['command'] ?? '');
        if ($command === '')
            $command = trim(preg_replace('~[^a-z0-9]+~', '-', strtolower((string)($manifest['name'] ?? basename($root)))) ?? '', '-');
        return $command;
    }

    /** The newest file in dist/ (what `phpxe-desktop build` made), if any. */
    public static function Built(string $root, array $manifest = []): ?array
    {
        $files = array_filter(glob("$root/dist/*") ?: [], 'is_file');
        if (!$files)
            return null;
        usort($files, fn($a, $b) => filemtime($b) <=> filemtime($a));
        return ['path' => $files[0], 'name' => basename($files[0]), 'size' => filesize($files[0]), 'time' => filemtime($files[0])];
    }

    // region files

    /**
     * The folder's files as a tree: [['name', 'path' (relative), 'dir', 'children'|'ext']], folders first.
     */
    public static function Tree(string $root): array
    {
        $count = 0;
        $tree = self::Walk(rtrim($root, '/'), '', $count);
        // A prepared project's app/ is made by its script from the files here: editing it would be undone.
        if (self::IsPrepared(rtrim($root, '/')))
            $tree = array_values(array_filter($tree, fn($node) => $node['path'] !== self::PREPARED));
        return $tree;
    }

    /** True for a prepared project's folder (see PREPARE). */
    public static function IsPrepared(string $root): bool
    {
        return is_file("$root/phpxe-desktop.json") && !is_file("$root/composer.json") && is_file("$root/" . self::PREPARE);
    }

    /** The job step that (re)makes a prepared project's app folder, or null for any other project. */
    public static function PrepareStep(array $project): ?array
    {
        if (($project['prepare'] ?? null) === null)
            return null;
        $script = "{$project['path']}/{$project['prepare']}";
        return ['label' => $project['prepare'] . ' (makes ' . self::PREPARED . '/)', 'argv' => is_executable($script) ? [$script] : ['bash', $script], 'cwd' => $project['path']];
    }

    private static function Walk(string $root, string $rel, int &$count): array
    {
        $dir = $rel === '' ? $root : "$root/$rel";
        $names = @scandir($dir) ?: [];
        $dirs = $files = [];
        foreach ($names as $name)
        {
            if ($name === '.' || $name === '..' || $count >= self::MAX_FILES)
                continue;
            $path = $rel === '' ? $name : "$rel/$name";
            if (is_dir("$dir/$name"))
            {
                if (in_array($name, self::SKIP, true) || $path === 'public/plugins' || is_link("$dir/$name"))
                    continue;
                $count++;
                $dirs[] = ['name' => $name, 'path' => $path, 'dir' => true, 'children' => self::Walk($root, $path, $count)];
            }
            elseif (is_file("$dir/$name"))
            {
                $count++;
                $files[] = ['name' => $name, 'path' => $path, 'dir' => false, 'ext' => self::Ext($name), 'text' => self::IsText($name)];
            }
        }
        $sort = fn($a, $b) => strnatcasecmp($a['name'], $b['name']);
        usort($dirs, $sort);
        usort($files, $sort);
        return [...$dirs, ...$files];
    }

    public static function Ext(string $name): string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        return $ext === '' && str_starts_with($name, '.') ? strtolower(substr($name, 1)) : $ext;
    }

    public static function IsText(string $name): bool
    {
        return in_array(self::Ext($name), self::TEXT, true) || in_array($name, ['Makefile', 'LICENSE', 'Dockerfile'], true);
    }

    /**
     * A relative path inside the app, made safe: no absolute paths, no "..", nothing inside SKIP folders. Returns the
     * full path (which needn't exist yet), or null.
     */
    /**
     * A Composer package to add: "vendor/name" or "vendor/name:constraint" (Composer's own name rules; a constraint of
     * versions and operators only). Returns [name, constraint] or throws. Never an option (it can't start with -).
     */
    public static function PackageArg(string $spec): array
    {
        $spec = trim($spec);
        [$name, $constraint] = array_pad(explode(':', $spec, 2), 2, '');
        $name = strtolower(trim($name));
        $constraint = trim($constraint);
        if (!preg_match('#^[a-z0-9]([_.-]?[a-z0-9]+)*/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$#', $name))
            throw new \InvalidArgumentException("\"$spec\" isn't a Composer package name (vendor/package, like monolog/monolog).");
        if ($constraint !== '' && (strlen($constraint) > 60 || !preg_match('#^[\w.*^~<>=|!, @-]+$#', $constraint) || str_starts_with($constraint, '-')))
            throw new \InvalidArgumentException("\"$constraint\" isn't a version constraint (like ^3.0).");
        return [$name, $constraint];
    }

    /**
     * A Git repository to clone into an app: an https:// address, or GitHub's owner/repo. Never a local path, ssh, or a
     * transport like ext:: (git runs them as commands).
     */
    public static function RepoUrl(string $repo): string
    {
        $repo = trim($repo);
        if (preg_match('#^[A-Za-z0-9][A-Za-z0-9_.-]*/[A-Za-z0-9][A-Za-z0-9_.-]*$#', $repo) && !str_contains($repo, '..'))
            return 'https://github.com/' . preg_replace('#\.git$#', '', $repo) . '.git';
        if (preg_match('#^https://[A-Za-z0-9.-]+(:\d+)?/[A-Za-z0-9_.~/%-]+$#', $repo) && !str_contains($repo, '..'))
            return $repo;
        throw new \InvalidArgumentException("\"$repo\" isn't a repository to clone: an https:// address, or owner/repo on GitHub.");
    }

    /** The steps that clone $repo (RepoUrl) into $rel inside the app (a new folder), at $ref (a branch or tag; '' = default). */
    public static function CloneIntoSteps(string $root, string $repo, string $rel, string $ref = ''): array
    {
        $url = self::RepoUrl($repo);
        $dest = self::Resolve($root, $rel);
        if ($dest === null)
            throw new \InvalidArgumentException('Give it a folder inside the app (like lib/parser).');
        if (file_exists($dest))
            throw new \InvalidArgumentException(trim($rel, '/') . ' is already there: pick a new folder.');
        if ($ref !== '' && (!preg_match('#^[\w][\w.\-/]*$#', $ref) || str_contains($ref, '..')))
            throw new \InvalidArgumentException("\"$ref\" isn't a branch or tag name.");
        $argv = ['git', 'clone', '--depth', '1', ...($ref !== '' ? ['--branch', $ref] : []), '--', $url, $dest];
        return [['label' => "git clone $url → " . trim($rel, '/'), 'argv' => $argv, 'cwd' => $root]];
    }

    /** The steps that add a Composer package to the app (composer require [--dev]); the folder with vendor/ for prepared ones. */
    public static function RequireSteps(array $project, string $spec, bool $dev): array
    {
        [$name, $constraint] = self::PackageArg($spec);
        $dir = $project['app'] ?? $project['path'];
        if (!is_file("$dir/composer.json"))
            throw new \InvalidArgumentException("{$project['name']} has no composer.json.");
        if (Proc::Which('composer') === null)
            throw new \InvalidArgumentException('Adding a package needs Composer: install it first (see Setup).');
        $arg = $constraint !== '' ? "$name:$constraint" : $name;
        return [['label' => 'composer require ' . ($dev ? '--dev ' : '') . $arg, 'argv' => ['composer', 'require', ...($dev ? ['--dev'] : []), '--no-progress', '--', $arg], 'cwd' => $dir]];
    }

    public static function Resolve(string $root, string $rel): ?string
    {
        $rel = trim(str_replace('\\', '/', $rel), '/');
        if ($rel === '' || str_contains($rel, "\0"))
            return null;
        $parts = explode('/', $rel);
        foreach ($parts as $p)
            if ($p === '' || $p === '.' || $p === '..')
                return null;
        if (in_array($parts[0], self::SKIP, true))
            return null;
        // realpath() answers with backslashes on Windows: both sides are compared written one way.
        $root = rtrim(self::Slashes((string)realpath($root)), '/');
        if ($root === '')
            return null;
        $full = "$root/$rel";
        // What exists of it (the file, or its folder) must really be inside: no symlinks out.
        $probe = $full;
        while (!file_exists($probe) && $probe !== $root)
            $probe = dirname($probe);
        $real = realpath($probe);
        $real = $real === false ? false : self::Slashes($real);
        return $real !== false && ($real === $root || str_starts_with($real, "$root/")) ? $full : null;
    }

    /** A path with forward slashes (Windows takes them everywhere PHP does). $windows: tests say which system. */
    public static function Slashes(string $path, ?bool $windows = null): string
    {
        return ($windows ?? \Phpxe\Desktop\Places::IsWindows()) ? str_replace('\\', '/', $path) : $path;
    }

    /** @return array{path: string, content: string, ext: string, mtime: int} */
    public static function Read(string $root, string $rel): array
    {
        $full = self::Resolve($root, $rel);
        if ($full === null || !is_file($full))
            throw new \InvalidArgumentException("$rel isn't a file in this app.");
        if (!self::IsText(basename($full)))
            throw new \InvalidArgumentException(basename($full) . ' isn\'t a text file the editor opens.');
        if (filesize($full) > self::MAX_EDIT)
            throw new \InvalidArgumentException(basename($full) . ' is too big to edit here.');
        $content = (string)file_get_contents($full);
        if (str_contains($content, "\0") || !mb_check_encoding($content, 'UTF-8'))
            throw new \InvalidArgumentException(basename($full) . ' isn\'t UTF-8 text.');
        return ['path' => trim($rel, '/'), 'content' => $content, 'ext' => self::Ext($full), 'mtime' => filemtime($full)];
    }

    /**
     * Saves a file (written to a temporary name, then renamed). With $mtime, refuses when the file changed on disk
     * since it was opened (another editor). New files and their folders are made.
     */
    public static function Write(string $root, string $rel, string $content, ?int $mtime = null): int
    {
        $full = self::Resolve($root, $rel);
        if ($full === null)
            throw new \InvalidArgumentException("$rel can't be saved here.");
        if (!self::IsText(basename($full)))
            throw new \InvalidArgumentException('Only text files can be saved here.');
        if (strlen($content) > self::MAX_EDIT)
            throw new \InvalidArgumentException('That\'s too big to save here.');
        clearstatcache(true, $full);
        if ($mtime !== null && is_file($full) && filemtime($full) !== $mtime)
            throw new ConflictException(basename($full) . ' changed on disk since you opened it.');
        if (!is_dir(dirname($full)) && !@mkdir(dirname($full), 0775, true))
            throw new \RuntimeException('Couldn\'t make the folder ' . dirname($rel) . '.');
        $tmp = dirname($full) . '/.' . basename($full) . '.xe-developer-' . bin2hex(random_bytes(3));
        if (file_put_contents($tmp, $content) === false)
            throw new \RuntimeException("Couldn't write $rel.");
        if (is_file($full))
            @chmod($tmp, fileperms($full) & 0777);
        rename($tmp, $full);
        clearstatcache(true, $full);
        return filemtime($full);
    }

    public static function Create(string $root, string $rel, bool $folder): void
    {
        $full = self::Resolve($root, $rel);
        if ($full === null)
            throw new \InvalidArgumentException('That name can\'t be used here.');
        if (file_exists($full))
            throw new \InvalidArgumentException("$rel is already there.");
        if ($folder)
        {
            if (!@mkdir($full, 0775, true))
                throw new \RuntimeException("Couldn't make $rel.");
            return;
        }
        if (!self::IsText(basename($full)))
            throw new \InvalidArgumentException('Give it a text file\'s extension, like .html, .php, .css or .js.');
        self::Write($root, $rel, self::Starter($rel));
    }

    /** What a new file starts with. */
    public static function Starter(string $rel): string
    {
        $name = pathinfo($rel, PATHINFO_FILENAME);
        return match (self::Ext($rel))
        {
            'html' => str_starts_with($rel, 'pages/')
                ? "<layout title=\"" . ucfirst(str_replace('-', ' ', $name)) . "\">\n    <h1>" . ucfirst(str_replace('-', ' ', $name)) . "</h1>\n</layout>\n"
                : "<div class=\"$name\">\n    <children />\n</div>\n",
            'php' => "<?php\n\n",
            'json' => "{\n}\n",
            default => '',
        };
    }

    public static function Rename(string $root, string $from, string $to): void
    {
        $a = self::Resolve($root, $from);
        $b = self::Resolve($root, $to);
        if ($a === null || !file_exists($a) || $b === null)
            throw new \InvalidArgumentException('That can\'t be renamed to that.');
        if (file_exists($b))
            throw new \InvalidArgumentException("$to is already there.");
        if (!is_dir(dirname($b)))
            @mkdir(dirname($b), 0775, true);
        if (!@rename($a, $b))
            throw new \RuntimeException("Couldn't rename $from.");
    }

    /** Deletes a file, or an empty folder (never a folder with things in it). */
    public static function Delete(string $root, string $rel): void
    {
        $full = self::Resolve($root, $rel);
        if ($full === null || !file_exists($full) || in_array(trim($rel, '/'), ['phpxe-desktop.json', 'composer.json'], true))
            throw new \InvalidArgumentException("$rel can't be deleted here.");
        if (is_dir($full))
        {
            if (count(scandir($full)) > 2)
                throw new \InvalidArgumentException('Only empty folders can be deleted here: empty it first.');
            rmdir($full);
            return;
        }
        unlink($full);
    }

    // endregion

    // region components and building

    /** The app's own components: [['name', 'path' (relative)]]. */
    public static function Components(string $root): array
    {
        $config = is_file("$root/phpxe.json") ? (json_decode((string)file_get_contents("$root/phpxe.json"), true) ?: []) : [];
        $dirs = [];
        if (isset($config['componentDirectory']))
            $dirs[] = trim($config['componentDirectory'], '/');
        elseif (is_dir("$root/components"))
            $dirs[] = 'components';
        // xepress: each theme's components.
        foreach (glob("$root/themes/*/components", GLOB_ONLYDIR) ?: [] as $d)
            $dirs[] = substr($d, strlen($root) + 1);
        $out = [];
        foreach ($dirs as $d)
        {
            if (!is_dir("$root/$d"))
                continue;
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$d", \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f)
                if ($f->getExtension() === 'html')
                    $out[] = ['name' => $f->getBasename('.html'), 'path' => substr($f->getPathname(), strlen($root) + 1)];
        }
        foreach ($config['components'] ?? [] as $name => $def)
            if (is_array($def))
                $out[] = ['name' => (string)$name, 'path' => (string)($def['template'] ?? '')];
        usort($out, fn($a, $b) => strcmp($a['name'], $b['name']));
        return $out;
    }

    /** The commands that compile an app's templates (its manifest's dev.run; xepress: bin/xepress build). */
    public static function BuildCommands(array $project): array
    {
        if ($project['kind'] === 'xepress')
            return [[...Proc::AppPhp(), 'bin/xepress', 'build']];
        if (!empty($project['site']))
            return !empty($project['composerBuild']) ? [['composer', 'build']]
                : ($project['phpxe'] && is_dir("{$project['path']}/pages") ? [['vendor/bin/phpxe', 'build', 'pages', 'build', '--config=phpxe.json', '--format=php']] : []);
        $out = [];
        foreach ((array)($project['manifest']['dev']['run'] ?? []) as $cmd)
            if (is_string($cmd) && trim($cmd) !== '')
                $out[] = Proc::Split($cmd);
        return $out;
    }

    /**
     * Compiles the app now (after a save): ['ok', 'out', 'errors' => [['file', 'line', 'column', 'message']]].
     * ok null = there's nothing to compile (or packages aren't installed yet).
     */
    public static function Check(array $project): array
    {
        $root = $project['app'] ?? $project['path'];
        $commands = self::BuildCommands($project);
        if ($commands === [])
            return ['ok' => null, 'out' => !empty($project['site']) ? 'This site has no build step (a "build" script in composer.json).' : 'This app has no build step (dev.run in phpxe-desktop.json).', 'errors' => []];
        if (!$project['installed'])
            return ['ok' => null, 'out' => ($project['prepare'] ?? null) !== null
                ? "Its app folder isn't made yet: run {$project['prepare']} (Packages → Install)."
                : 'Its packages aren\'t installed yet: run composer install (Packages → Install).', 'errors' => []];
        $out = '';
        // A prepared project's edits reach its app folder through the script (paths in errors then match both).
        if ($step = self::PrepareStep($project))
        {
            $r = Proc::Run($step['argv'], $step['cwd'], 300);
            $out .= $r['out'];
            if ($r['code'] !== 0)
                return ['ok' => false, 'out' => trim($out), 'errors' => []];
        }
        foreach ($commands as $argv)
        {
            if (($argv[0] ?? '') === 'php')
                array_splice($argv, 0, 1, Proc::AppPhp());
            $r = Proc::Run($argv, $root, 120);
            $out .= $r['out'];
            if ($r['code'] !== 0)
                return ['ok' => false, 'out' => trim($out), 'errors' => self::Errors($out, $root)];
        }
        return ['ok' => true, 'out' => trim($out), 'errors' => []];
    }

    /** "…/components/x.html:12:5" (or "line 12") mentions in compiler output → where. */
    public static function Errors(string $out, string $root): array
    {
        $errors = [];
        $root = rtrim(self::Slashes((string)realpath($root)), '/');
        foreach (explode("\n", $out) as $line)
        {
            if (!preg_match('~((?:/|\b)[\w./\-]+\.(?:html|php|json))\)?(?::|, line |\(line )(\d+)(?::(\d+))?~', $line, $m))
                continue;
            $file = $m[1];
            if ($root !== '' && str_starts_with($file, "$root/"))
                $file = substr($file, strlen($root) + 1);
            if (Paths::IsAbsolute($file) || str_starts_with($file, 'vendor/'))
                continue;
            $errors[] = ['file' => $file, 'line' => (int)$m[2], 'column' => (int)($m[3] ?? 0), 'message' => trim($line)];
        }
        return $errors;
    }

    // endregion

    // region new apps

    /** "My App" → "my-app" */
    public static function Slug(string $name): string
    {
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)) ?? '', '-');
        return $slug === '' ? 'app' : $slug;
    }

    public static function ValidId(string $id): bool
    {
        return (bool)preg_match('/^[A-Za-z0-9_\-]+(\.[A-Za-z0-9_\-]+)+$/', $id);
    }

    /**
     * Checks a new app's details and returns the job's steps. $folder = the new app's folder (absolute; it must not
     * exist, or be empty), $tool = the phpxe-desktop command.
     */
    public static function NewSteps(string $template, string $folder, string $name, string $id, ?string $tool, ?string $toolVersion = null): array
    {
        if (!isset(self::TEMPLATES[$template]))
            throw new \InvalidArgumentException('Pick a template.');
        $site = in_array($template, self::SITE_TEMPLATES, true);
        if ($template === 'console' && $tool !== null && $toolVersion !== null && version_compare($toolVersion, self::CONSOLE_SINCE, '<'))
            throw new \InvalidArgumentException("Command-line apps need phpxe-desktop " . self::CONSOLE_SINCE . " or newer (you have $toolVersion): update it on Setup.");
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 60 || preg_match('/[\x00-\x1F"\\\\]/', $name))
            throw new \InvalidArgumentException('Give it a name (up to 60 characters, no quotes).');
        if (!$site && !self::ValidId($id))
            throw new \InvalidArgumentException('The id is reverse-DNS, like com.yourname.myapp (letters, digits, - and _ between dots).');
        $folder = Paths::Clean($folder);
        if (!Paths::IsAbsolute($folder) || str_contains($folder, "\0") || preg_match('~(^|/)\.\.?(/|$)~', $folder))
            throw new \InvalidArgumentException('Choose where the app goes (a full path' . (\Phpxe\Desktop\Places::IsWindows() ? ', like C:\\dev\\name' : ', like /home/you/name') . ').');
        $parent = dirname($folder);
        if (!is_dir($parent))
            throw new \InvalidArgumentException("$parent isn't there.");
        if (!is_writable($parent))
            throw new \InvalidArgumentException("You can't make folders in $parent (it isn't yours).");
        if (file_exists($folder) && (!is_dir($folder) || count(array_diff(scandir($folder), ['.', '..', '.git'])) > 0))
            throw new \InvalidArgumentException("$folder already has things in it: pick a new folder.");

        if ($template === 'xepress-site' || $template === 'xepress')
        {
            if (Proc::Which('git') === null)
                throw new \InvalidArgumentException('A new xepress ' . ($site ? 'site' : 'app') . ' needs Git: install it first (see Setup).');
            if (Proc::Which('composer') === null)
                throw new \InvalidArgumentException('A new xepress ' . ($site ? 'site' : 'app') . ' needs Composer: install it first (see Setup).');
            $clone = file_exists($folder)
                ? [['label' => 'Fetch xepress', 'argv' => ['git', 'clone', '--depth', '1', self::XEPRESS_REPO, '.'], 'cwd' => $folder]]
                : [['label' => 'Fetch xepress', 'argv' => ['git', 'clone', '--depth', '1', self::XEPRESS_REPO, $folder]]];
            $install = ['label' => 'composer install', 'argv' => ['composer', 'install', '--no-progress'], 'cwd' => $folder];
            if ($site)
                return [
                    ...$clone,
                    // xepress's own repository stays reachable for updates (git pull upstream main); origin is free for yours.
                    ['label' => 'Keep xepress as "upstream"', 'argv' => ['git', 'remote', 'rename', 'origin', 'upstream'], 'cwd' => $folder],
                    $install,
                ];
            return [
                ...$clone,
                ['label' => 'Make it a desktop app (phpxe-desktop.json)', 'write' => ['path' => "$folder/phpxe-desktop.json", 'content' => self::XepressManifest($name, $id)]],
                $install,
                self::ReleaseFilesStep($folder),
            ];
        }
        if ($site)
        {
            if (Proc::Which('composer') === null)
                throw new \InvalidArgumentException('A new site needs Composer: install it first (see Setup).');
            $steps = [];
            foreach (self::SiteFiles($name) as $rel => $content)
                $steps[] = ['label' => "Write $rel", 'write' => ['path' => "$folder/$rel", 'content' => $content]];
            return [
                ...$steps,
                ['label' => 'composer install', 'argv' => ['composer', 'install', '--no-progress'], 'cwd' => $folder],
                ['label' => 'composer build', 'argv' => ['composer', 'build'], 'cwd' => $folder],
            ];
        }
        if ($tool === null)
            throw new \InvalidArgumentException('Install phpxe-desktop first (Setup).');
        return [
            ['label' => "phpxe-desktop new ({$template})", 'argv' => [$tool, 'new', $folder, '--template', $template, '--name', $name, '--id', $id]],
            self::ReleaseFilesStep($folder),
        ];
    }

    // endregion

    // region release files

    /**
     * What a repository needs to release the app from GitHub (the file in the app => its template in
     * templates/release/), written by AddReleaseFiles. The same files every xe-* app has: keep them identical to
     * xe-deploy's (a fix there is a fix here).
     */
    public const RELEASE_FILES = [
        '.github/workflows/release.yml' => 'release.yml',            // a pushed tag v<version> → signed files on a GitHub release
        'bin/release.sh' => 'release.sh',                             // what that workflow runs (works on your own computer too)
        '.github/workflows/phpxe-update.yml' => 'phpxe-update.yml',  // a pull request when phpxe is released: on its notice, weekly, by hand
    ];
    /** The PHP extensions phpxe-update.yml installs when the manifest names none: the shared workflow's own default. */
    public const UPDATE_EXTENSIONS = 'pdo_sqlite, mbstring, gd, zip, sodium, fileinfo';

    /** The release files a desktop app's folder doesn't have yet (paths relative to it). */
    public static function ReleaseFilesMissing(string $root): array
    {
        $root = rtrim($root, '/');
        return array_values(array_filter(array_keys(self::RELEASE_FILES), fn($rel) => !is_file("$root/$rel")));
    }

    /** The job step that readies a new app for releases (AddReleaseFiles, once the template's files are there). */
    public static function ReleaseFilesStep(string $folder): array
    {
        return ['label' => 'Release files: the GitHub workflow, bin/release.sh, phpxe updates', 'argv' => Proc::Script(dirname(__DIR__) . '/bin/release-files.php', $folder)];
    }

    /**
     * Readies a desktop app for releases through xe-deploy and xe-market: writes the release files it lacks (never
     * over one it has) and, in phpxe-desktop.json, sets build.protect to "pack" when nothing is set (releases carry
     * their code packed: xe-deploy and xe-market's default list take nothing else) and keeps bin/release.sh and dist/
     * out of the build. phpxe-update.yml gets the manifest's PHP extensions and checks with `composer test` when
     * composer.json has that script, else with `composer build`. Returns one line per thing done or left as it was.
     */
    public static function AddReleaseFiles(string $root): array
    {
        $root = rtrim($root, '/');
        $file = "$root/phpxe-desktop.json";
        $manifest = is_file($file) ? json_decode((string)file_get_contents($file)) : null;   // objects: an empty {} must stay one
        if (!$manifest instanceof \stdClass)
            throw new \InvalidArgumentException('Only a desktop app (a folder with a phpxe-desktop.json) is released this way.');
        $composer = is_file("$root/composer.json") ? json_decode((string)file_get_contents("$root/composer.json"), true) : null;
        $hasTests = isset($composer['scripts']['test']);
        $extensions = array_values(array_filter((array)($manifest->php->extensions ?? []), fn($e) => is_string($e) && preg_match('/^[a-z0-9_]+$/i', $e)));
        $fill = ['__EXTENSIONS__' => $extensions ? implode(', ', $extensions) : self::UPDATE_EXTENSIONS, '__TEST__' => $hasTests ? 'composer test' : 'composer build'];
        $done = [];
        foreach (self::RELEASE_FILES as $rel => $template)
        {
            if (is_file("$root/$rel"))
            {
                $done[] = "$rel was there already.";
                continue;
            }
            $content = (string)file_get_contents(dirname(__DIR__) . "/templates/release/$template");
            if ($content === '')
                throw new \RuntimeException("xe-developer's template $template is missing.");
            $dir = dirname("$root/$rel");
            if (!is_dir($dir) && !@mkdir($dir, 0775, true))
                throw new \RuntimeException("Couldn't make $dir.");
            if (@file_put_contents("$root/$rel", strtr($content, $fill)) === false)
                throw new \RuntimeException("Couldn't write $rel.");
            if (str_ends_with($rel, '.sh'))
                @chmod("$root/$rel", 0755);
            $done[] = "Wrote $rel." . ($template === 'phpxe-update.yml' && !$hasTests ? ' It checks an update with composer build: composer.json has no "test" script yet (change test: there once it has).' : '');
        }
        $changed = false;
        $build = ($manifest->build ?? null) instanceof \stdClass ? $manifest->build : new \stdClass();
        if (!isset($build->protect))
        {
            $build->protect = 'pack';
            $changed = true;
            $done[] = 'build.protect is "pack" now: releases carry their code packed.';
        }
        elseif ($build->protect !== 'pack')
            $done[] = "build.protect stays \"{$build->protect}\": xe-deploy releases packed apps only, so make it \"pack\" before a release.";
        $exclude = is_array($build->exclude ?? null) ? $build->exclude : [];
        foreach (['bin/release.sh', 'dist/'] as $x)
            if (!in_array($x, $exclude, true))
            {
                $exclude[] = $x;
                $changed = true;
                $done[] = "$x is in build.exclude now.";
            }
        if ($changed)
        {
            $build->exclude = $exclude;
            $manifest->build = $build;
            file_put_contents($file, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        }
        return $done;
    }

    /**
     * The "phpxe website" template's files for $name: templates/site.json (made from templates/site/ by
     * bin/site-template.php), __NAME__ and __SLUG__ filled in. Names are checked by NewSteps (no quotes or backslashes);
     * in HTML they're escaped, in JSON they're encoded.
     */
    public static function SiteFiles(string $name): array
    {
        $files = json_decode((string)file_get_contents(dirname(__DIR__) . '/templates/site.json'), true);
        $out = [];
        foreach (is_array($files) ? $files : [] as $rel => $content)
        {
            $n = match (true) {
                str_ends_with($rel, '.json') => substr(json_encode($name, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1),
                str_ends_with($rel, '.html') => str_replace('{', '&#123;', htmlspecialchars($name, ENT_QUOTES)), // { would start a phpxe variable
                str_ends_with($rel, '.php') => str_replace(['*/', "\n"], ['* /', ' '], $name),
                default => $name,
            };
            $out[$rel] = str_replace(['__NAME__', '__SLUG__'], [$n, self::Slug($name)], (string)$content);
        }
        return $out;
    }

    /** phpxe-desktop.json for an xepress checkout (phpxe-desktop's examples/xepress, with your name and id). */
    public static function XepressManifest(string $name, string $id): string
    {
        $m = [
            'id' => $id,
            'name' => $name,
            'version' => '0.1.0',
            'description' => 'An xepress site as a desktop app.',
            'docroot' => 'public',
            'entry' => 'public/index.php',
            'php' => [
                'version' => '>=8.2',
                'extensions' => ['pdo_sqlite', 'mbstring', 'json', 'zip', 'gd'],
                'ini' => ['memory_limit' => '512M', 'upload_max_filesize' => '64M', 'post_max_size' => '64M'],
                'workers' => 4,
            ],
            'window' => ['width' => 1280, 'height' => 860, 'minWidth' => 720, 'minHeight' => 500],
            'env' => [
                'XEPRESS_STORAGE' => '{data}/storage',
                'XEPRESS_UPLOADS' => '{data}/uploads',
                'XEPRESS_BUILD' => '{data}/build',
                'XEPRESS_SOURCE' => '{hash}',
                'XEPRESS_REWRITE' => '1',
                'XEPRESS_UPDATES' => '0',
            ],
            'mounts' => ['/uploads' => '{data}/uploads'],
            'folders' => ['{data}/storage', '{data}/build'],
            'build' => [
                'mode' => 'bundled',
                'exclude' => ['tests/', 'docs/', 'marketplace/', 'storage/', 'public/uploads/', 'build/', 'sub/', 'deploy.json', '*.md', 'phpunit.xml*', '.github/'],
            ],
            'dev' => ['watch' => ['src', 'views', 'themes', 'plugins', 'public/assets'], 'run' => []],
            'install' => ['categories' => ['Office', 'Development']],
        ];
        return json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    /** An existing xepress checkout (or any PHP folder) made into an app: write phpxe-desktop.json. */
    public static function MakeDesktop(string $root, string $name, string $id): void
    {
        if (is_file("$root/phpxe-desktop.json"))
            throw new \InvalidArgumentException('It\'s an app already.');
        $site = self::InspectSite($root);
        if ($site === null)
            throw new \InvalidArgumentException('That folder has no phpxe-desktop.json. Pick an app\'s folder, or a phpxe site or xepress checkout to make into one.');
        if (!self::ValidId($id))
            throw new \InvalidArgumentException('The id is reverse-DNS, like com.yourname.myapp.');
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 60 || preg_match('/[\x00-\x1F"\\\\]/', $name))
            throw new \InvalidArgumentException('Give it a name (up to 60 characters, no quotes).');
        file_put_contents("$root/phpxe-desktop.json", $site['kind'] === 'xepress' ? self::XepressManifest($name, $id) : self::SiteManifest($site, $name, $id));
    }

    /** phpxe-desktop.json for a phpxe site: its docroot and front controller, its build step before builds and runs. */
    public static function SiteManifest(array $site, string $name, string $id): string
    {
        $build = self::BuildCommands($site);
        $line = $build ? implode(' ', $build[0]) : '';
        $m = [
            'id' => $id,
            'name' => $name,
            'version' => '0.1.0',
            'description' => $site['description'] !== '' ? $site['description'] : "$name as a desktop app.",
            'docroot' => $site['docroot'],
            'entry' => $site['router'] ?? ($site['docroot'] === '.' ? 'index.php' : "{$site['docroot']}/index.php"),
            'php' => ['version' => '>=8.2', 'extensions' => ['json']],
            'window' => ['width' => 1100, 'height' => 760],
            'build' => ['mode' => 'bundled', 'before' => $line !== '' ? [$line] : [], 'exclude' => ['*.md', 'tests/', 'pages/', 'composer.lock', 'storage/']],
            'dev' => ['watch' => ['pages', 'components', 'src', 'public'], 'run' => $line !== '' ? [$line] : []],
        ];
        return json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    // endregion

    // region run and build options

    public const RUN_DEFAULTS = ['runtime' => '', 'args' => '', 'port' => 0, 'show' => 'window'];
    /** What Serve shows once a site answers: a preview window (phpxe-desktop's browser window), the browser, nothing. */
    public const SHOW = ['window', 'browser', 'none'];
    public const BUILD_DEFAULTS = ['mode' => '', 'runtime' => '', 'out' => '', 'skipBefore' => false, 'install' => false, 'protect' => '', 'sign' => false];
    /** phpxe-desktop's build.protect ('' = as the app's phpxe-desktop.json says). */
    public const PROTECT = ['none', 'strip', 'pack'];

    /** An app's saved Run and Build options (setting options:<path>), with defaults filled in. */
    public static function Options(Store $store, string $root): array
    {
        $o = $store->Get("options:$root");
        $o = is_array($o) ? $o : [];
        return [
            'run' => array_intersect_key(($o['run'] ?? []) + self::RUN_DEFAULTS, self::RUN_DEFAULTS),
            'build' => array_intersect_key(($o['build'] ?? []) + self::BUILD_DEFAULTS, self::BUILD_DEFAULTS),
        ];
    }

    /** Checks and saves them. 'saveToManifest' also writes build.mode/build.runtime into phpxe-desktop.json. */
    public static function SaveOptions(Store $store, array $project, array $in): array
    {
        $root = $project['path'];
        $run = (array)($in['run'] ?? []);
        $build = (array)($in['build'] ?? []);
        $clean = [
            'run' => [
                'runtime' => self::RuntimeChoice((string)($run['runtime'] ?? '')),
                'args' => trim((string)($run['args'] ?? '')),
                'port' => (int)($run['port'] ?? 0),
                'show' => in_array($run['show'] ?? 'window', self::SHOW, true) ? (string)($run['show'] ?? 'window') : throw new \InvalidArgumentException('Show it in a window, in the browser, or not at all.'),
            ],
            'build' => [
                'mode' => in_array($build['mode'] ?? '', ['', ...self::Modes($project)], true) ? (string)($build['mode'] ?? '') : throw new \InvalidArgumentException(empty($project['console']) ? 'The mode is bundled or system.' : 'The mode is bundled, system or script.'),
                'runtime' => self::RuntimeChoice((string)($build['runtime'] ?? '')),
                'out' => trim((string)($build['out'] ?? '')),
                'skipBefore' => !empty($build['skipBefore']),
                'install' => !empty($build['install']),
                'protect' => in_array($build['protect'] ?? '', ['', ...self::PROTECT], true) ? (string)($build['protect'] ?? '') : throw new \InvalidArgumentException('Protect is none, strip or pack.'),
                'sign' => !empty($build['sign']),
            ],
        ];
        if ($clean['run']['port'] !== 0 && ($clean['run']['port'] < 1024 || $clean['run']['port'] > 65535))
            throw new \InvalidArgumentException('The port is 1024 to 65535 (or empty: one of its own).');
        if (strlen($clean['run']['args']) > 500)
            throw new \InvalidArgumentException('That\'s a lot of arguments.');
        Proc::Split($clean['run']['args']); // must split cleanly
        $out = $clean['build']['out'];
        if ($out !== '' && (str_contains($out, "\0") || preg_match('~(^|/)\.\.(/|$)~', $out) || !preg_match('#^[\w./\-~ ]+$#u', $out)))
            throw new \InvalidArgumentException('Give the built file a plain path (inside the app, or a full path).');
        $store->Set("options:$root", $clean);

        if (!empty($in['saveToManifest']))
        {
            $file = "$root/phpxe-desktop.json";
            $m = json_decode((string)@file_get_contents($file), true);
            if (!is_array($m))
                throw new \InvalidArgumentException('phpxe-desktop.json couldn\'t be read.');
            $m['build'] = is_array($m['build'] ?? null) ? $m['build'] : [];
            if ($clean['build']['mode'] !== '')
                $m['build']['mode'] = $clean['build']['mode'];
            if ($clean['build']['runtime'] !== '')
                $m['build']['runtime'] = $clean['build']['runtime'];
            else
                unset($m['build']['runtime']);
            if ($clean['build']['protect'] !== '')
                $m['build']['protect'] = $clean['build']['protect'];
            file_put_contents($file, json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        }
        return $clean;
    }

    /** '' (phpxe-desktop chooses), a runtime's name, or a full path to a runtime folder/.tar.gz/php. */
    private static function RuntimeChoice(string $v): string
    {
        $v = trim($v);
        if ($v === '' || Runtimes::ValidName($v) || (Paths::IsAbsolute($v) && file_exists($v)))
            return $v;
        throw new \InvalidArgumentException("There's no runtime \"$v\".");
    }

    /** build.mode choices: script (a PHP file run by the PHP where it runs) is for console apps only. */
    public static function Modes(array $project): array
    {
        return empty($project['console']) ? ['bundled', 'system'] : ['bundled', 'system', 'script'];
    }

    /**
     * phpxe-desktop run's command line with these options. A console app's arguments go after `--`, so phpxe-desktop
     * passes them on as they are (its own options look the same).
     */
    public static function RunArgv(string $exe, string $root, array $o, bool $console = false): array
    {
        $argv = [$exe, 'run', $root];
        if ($o['runtime'] !== '')
            array_push($argv, '--runtime', $o['runtime']);
        $args = Proc::Split($o['args']);
        if ($console)
            $argv[] = '--';
        if ($args)
            array_push($argv, ...$args); // the app gets these (after the folder)
        return $argv;
    }

    /** An argv as a line for a shell (the terminal a console app runs in). */
    public static function ShellLine(array $argv): string
    {
        return implode(' ', array_map(fn($a) => preg_match('#^[\w./=:@+,-]+$#', $a) ? $a : escapeshellarg($a), $argv));
    }

    /** The step that installs a built file: a console app's own options are --phpxe-*. */
    public static function InstallArgv(array $project, array $o): array
    {
        return [self::BuiltFile($project, $o), empty($project['console']) ? '--install' : '--phpxe-install'];
    }

    /** Where a build puts the file: -o, else dist/<command> (install.command, else the name in lowercase-with-dashes). */
    public static function BuiltFile(array $project, array $o): string
    {
        $root = $project['path'];
        if ($o['out'] !== '')
            return Paths::IsAbsolute($o['out']) ? $o['out'] : "$root/{$o['out']}";
        return "$root/dist/" . self::Command($project['manifest'] ?? [], $root);
    }

    /** phpxe-desktop build's command line with these options. */
    public static function BuildArgv(string $exe, string $root, array $o, ?array $project = null): array
    {
        $root = $project['path'] ?? $root;
        $argv = [$exe, 'build', $project['app'] ?? $root];
        if ($o['mode'] !== '')
            array_push($argv, '--mode', $o['mode']);
        if ($o['runtime'] !== '' && !in_array($o['mode'], ['system', 'script'], true))
            array_push($argv, '--runtime', $o['runtime']);
        if ($o['out'] !== '')
            array_push($argv, '-o', Paths::IsAbsolute($o['out']) ? $o['out'] : "$root/{$o['out']}");
        elseif ($project !== null && ($project['prepare'] ?? null) !== null)
            array_push($argv, '-o', self::BuiltFile($project, $o));
        if ($o['skipBefore'])
            $argv[] = '--skip-before';
        if (($o['protect'] ?? '') !== '')
            array_push($argv, '--protect', $o['protect']);
        if (!empty($o['sign']))
            array_push($argv, '--sign', Signing::KeyFile());
        return $argv;
    }

    // endregion
}
