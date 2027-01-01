<?php

namespace XeDeveloper;

use Phpxe\Desktop\Places;

/**
 * The PHPs phpxe-desktop can use (`phpxe-desktop runtime …`): ones to **bundle** inside built apps (folders with
 * bin/php + runtime.json in ~/.local/share/phpxe-desktop/runtimes) and this computer's PHPs that apps built with
 * `--mode system` run on (runtimes.json in ~/.config/phpxe-desktop and /etc/phpxe-desktop). Read straight from those
 * files; every change runs the phpxe-desktop command as a job.
 *
 * Getting a PHP to bundle: pack this computer's PHP (with its extensions and libraries), fetch the official static
 * build (phpxe-desktop's "runtimes" release), download a static build from static-php.dev (bin/fetch-php.php wraps
 * it as a runtime), or import a file.
 */
final class Runtimes
{
    public const STATIC_PHP = 'https://dl.static-php.dev/static-php-cli/common/';
    public const STATIC_PHP_PAGE = 'https://static-php.dev/en/guide/manual-build.html';
    public const WORKFLOW = 'https://github.com/' . Tool::REPO . '/actions/workflows/static-php.yml';

    public static function StoreDir(): string
    {
        return Places::RuntimeStore();
    }

    public static function UserConfig(): string
    {
        return Places::ToolConfig() . '/runtimes.json';
    }

    public const SYSTEM_CONFIG = '/etc/phpxe-desktop/runtimes.json';

    /** Everyone's runtimes.json: /etc/phpxe-desktop, %ProgramData%\phpxe-desktop on Windows. */
    public static function SystemConfig(): string
    {
        return Places::SystemConfig() . '/runtimes.json';
    }

    /** ['bundling' => [name, version, kind, target, extensions, size, path], 'system' => [name, php, version, default, scope], 'default'] */
    public static function List(): array
    {
        $bundling = [];
        foreach (glob(self::StoreDir() . '/*/runtime.json') ?: [] as $f)
        {
            $info = json_decode((string)file_get_contents($f), true);
            if (!is_array($info))
                continue;
            $dir = dirname($f);
            $bundling[] = [
                'name' => basename($dir),
                'version' => (string)($info['version'] ?? ''),
                'kind' => (string)($info['kind'] ?? ''),
                'target' => (string)($info['target'] ?? ''),
                'extensions' => array_values(array_filter((array)($info['extensions'] ?? []), 'is_string')),
                'size' => self::DirSize($dir),
                'path' => $dir,
            ];
        }
        usort($bundling, fn($a, $b) => version_compare($b['version'], $a['version']) ?: strcmp($a['name'], $b['name']));

        $system = [];
        $default = null;
        foreach ([self::SystemConfig() => 'everyone', self::UserConfig() => 'you'] as $file => $scope)
        {
            $c = json_decode((string)@file_get_contents($file), true);
            if (!is_array($c))
                continue;
            $default = is_string($c['default'] ?? null) ? $c['default'] : $default;
            foreach ((array)($c['runtimes'] ?? []) as $name => $r)
                if (is_string($name) && is_array($r) && is_string($r['php'] ?? null))
                {
                    $php = Paths::Plain($r['php']);
                    $system[$name] = ['name' => $name, 'php' => $php, 'version' => self::VersionOf($php), 'scope' => $scope, 'exists' => is_file($php)];
                }
        }
        foreach ($system as &$r)
            $r['default'] = $r['name'] === $default;
        unset($r);
        return ['bundling' => $bundling, 'system' => array_values($system), 'default' => $default];
    }

    /**
     * The PHP phpxe-desktop itself would use on this computer, for anything that needs one when the PATH has none
     * (Windows: the installer fetches a runtime and registers it, nothing is put on the PATH): the default of
     * runtimes.json (yours, then everyone's) when its file is there, else any registered one, else a bundling
     * runtime's own php. Read from the files alone, nothing is started. Null when there's none.
     */
    public static function DefaultPhp(): ?string
    {
        $known = [];
        $default = null;
        foreach ([self::UserConfig(), self::SystemConfig()] as $file)
        {
            $c = json_decode((string)@file_get_contents($file), true);
            if (!is_array($c))
                continue;
            $chosen = Paths::Plain((string)(($c['runtimes'][$c['default'] ?? ''] ?? [])['php'] ?? ''));
            if ($default === null && $chosen !== '' && is_file($chosen))
                $default = $chosen;
            foreach ((array)($c['runtimes'] ?? []) as $r)
                if (is_array($r) && is_string($r['php'] ?? null) && is_file(Paths::Plain($r['php'])))
                    $known[] = Paths::Plain($r['php']);
        }
        if ($default !== null)
            return $default;
        if ($known)
            return $known[0];
        foreach (glob(self::StoreDir() . '/*/runtime.json') ?: [] as $f)
        {
            $info = json_decode((string)file_get_contents($f), true);
            if (is_array($info) && (($info['target'] ?? Places::Target()) === Places::Target()))
                foreach ([dirname($f) . '/bin/php.exe', dirname($f) . '/bin/php'] as $php)
                    if (is_file($php))
                        return $php;
        }
        return null;
    }

    /** PHPs on this computer that aren't in the runtime config yet (what `runtime detect` would add), and php on the PATH. */
    public static function Found(array $system): array
    {
        $known = [];
        foreach ($system as $r)
            if (($real = realpath($r['php'])) !== false)
                $known[$real] = true;
        $out = [];
        // Windows has no usual folders for PHP: the one on the PATH, if any.
        $dirs = Places::IsWindows() ? [] : ['/usr/bin', '/usr/local/bin', '/opt/homebrew/bin', '/usr/local/php/bin'];
        foreach ($dirs as $dir)
            foreach (glob("$dir/php*") ?: [] as $p)
            {
                if (!preg_match('~^php(\d+(\.\d+)*)?$~', basename($p)) || ($real = realpath($p)) === false || isset($out[$real]) || !is_executable($real))
                    continue;
                $out[$real] = ['php' => $p, 'version' => self::VersionOf($p), 'known' => isset($known[$real])];
            }
        if (Places::IsWindows() && ($p = Proc::Which('php')) !== null && ($real = realpath($p)) !== false && !isset($out[$real]))
            $out[$real] = ['php' => $p, 'version' => self::VersionOf($p), 'known' => isset($known[$real])];
        return array_values(array_filter($out, fn($r) => $r['version'] !== ''));
    }

    public static function VersionOf(string $php): string
    {
        static $memo = [];
        if (!isset($memo[$php]))
        {
            $r = is_file($php) ? Proc::Run([$php, '-n', '-r', 'echo PHP_VERSION;'], null, 10) : ['code' => 1, 'out' => ''];
            $memo[$php] = $r['code'] === 0 && preg_match('~^\d+\.\d+\.\d+~', trim($r['out']), $m) ? $m[0] : '';
        }
        return $memo[$php];
    }

    public static function ValidName(string $name): bool
    {
        return (bool)preg_match('~^[A-Za-z0-9][A-Za-z0-9._\-]{0,60}$~', $name);
    }

    /**
     * Static PHP builds static-php.dev offers for this machine, newest patch of each minor version:
     * [['version', 'url', 'file']], newest first. $listing is the folder's index page (fetched when null). Linux only:
     * the download is wrapped by bin/fetch-php.php (tar, ldd), which Windows lacks; there `runtime fetch`
     * (phpxe-desktop's own Windows builds) is the way.
     */
    public static function StaticBuilds(?string $listing = null, ?string $arch = null): array
    {
        if ($arch === null && Places::IsWindows())
            return [];
        $arch ??= self::Arch();
        $listing ??= Tool::Fetch(self::STATIC_PHP) ?? '';
        $best = [];
        if (preg_match_all('~php-(\d+)\.(\d+)\.(\d+)-cli-linux-' . preg_quote($arch, '~') . '\.tar\.gz~', $listing, $m, PREG_SET_ORDER))
            foreach ($m as $hit)
            {
                $minor = "$hit[1].$hit[2]";
                $version = "$hit[1].$hit[2].$hit[3]";
                if ((int)$hit[1] >= 8 && (!isset($best[$minor]) || version_compare($version, $best[$minor]['version'], '>')))
                    $best[$minor] = ['version' => $version, 'file' => $hit[0], 'url' => self::STATIC_PHP . $hit[0]];
            }
        usort($best, fn($a, $b) => version_compare($b['version'], $a['version']));
        return array_values($best);
    }

    public static function Arch(): string
    {
        return Places::Arch();
    }

    // region job steps

    public static function DetectSteps(string $exe): array
    {
        return [['label' => 'phpxe-desktop runtime detect', 'argv' => [$exe, 'runtime', 'detect']]];
    }

    public static function PackSteps(string $exe, string $php, string $name): array
    {
        if (!self::IsAbsolute($php) || !is_file($php))
            throw new \InvalidArgumentException('Choose a php program on this computer.');
        $argv = [$exe, 'runtime', 'pack', $php];
        if ($name !== '')
        {
            if (!self::ValidName($name))
                throw new \InvalidArgumentException('A name is letters, digits, . - and _.');
            array_push($argv, '--name', $name);
        }
        return [['label' => "Pack $php", 'argv' => $argv]];
    }

    public static function FetchSteps(string $exe, string $minor): array
    {
        if (!preg_match('~^8\.\d$~', $minor))
            throw new \InvalidArgumentException('Which PHP: 8.3, 8.4…');
        return [['label' => "phpxe-desktop runtime fetch $minor", 'argv' => [$exe, 'runtime', 'fetch', $minor]]];
    }

    /** Download a static-php.dev build, make it a runtime folder, import it (Linux: see StaticBuilds). */
    public static function DownloadSteps(string $exe, string $url, string $tmp): array
    {
        if (Places::IsWindows())
            throw new \InvalidArgumentException('On Windows, download PHP with Fetch (phpxe-desktop\'s own builds).');
        if (!str_starts_with($url, self::STATIC_PHP) || !preg_match('~/php-(\d+\.\d+\.\d+)-cli-linux-[\w]+\.tar\.gz$~', $url, $m))
            throw new \InvalidArgumentException('That isn\'t one of static-php.dev\'s PHP builds.');
        $dir = $tmp . '/php-' . $m[1] . '-' . bin2hex(random_bytes(4));
        return [
            ['label' => "Download PHP $m[1] (static-php.dev)", 'argv' => Proc::Script(dirname(__DIR__) . '/bin/fetch-php.php', $url, $dir)],
            ['label' => 'Add it as a runtime to bundle', 'argv' => [$exe, 'runtime', 'import', "$dir/runtime", '--name', "php-$m[1]-static"]],
            ['label' => 'Tidy up', 'argv' => ['rm', '-rf', '--', $dir]],
        ];
    }

    /** A runtime .tar.gz or folder, or a php program (packed when it isn't static). */
    public static function ImportSteps(string $exe, string $source, string $name, string $tmp): array
    {
        if (!self::IsAbsolute($source) || !file_exists($source))
            throw new \InvalidArgumentException('Choose the file (or folder) on this computer.');
        if ($name !== '' && !self::ValidName($name))
            throw new \InvalidArgumentException('A name is letters, digits, . - and _.');
        $named = $name !== '' ? ['--name', $name] : [];
        $base = basename($source);
        if (is_dir($source) || preg_match('~\.(tar\.gz|tgz)$~', $base))
        {
            // A runtime (has runtime.json), or static-php.dev's tarball / a bare folder with a php inside: wrap it first.
            if (is_dir($source) ? self::HasRuntimeJson($source) : self::TarHasRuntimeJson($source))
                return [['label' => "Import $base", 'argv' => [$exe, 'runtime', 'import', $source, ...$named]]];
            if (Places::IsWindows())
                throw new \InvalidArgumentException('On Windows, import a runtime (a folder or .tar.gz with runtime.json), or pack a php program.');
            $dir = $tmp . '/import-' . bin2hex(random_bytes(4));
            return [
                ['label' => "Make $base a runtime", 'argv' => Proc::Script(dirname(__DIR__) . '/bin/fetch-php.php', $source, $dir)],
                ['label' => 'Add it as a runtime to bundle', 'argv' => [$exe, 'runtime', 'import', "$dir/runtime", ...$named]],
                ['label' => 'Tidy up', 'argv' => ['rm', '-rf', '--', $dir]],
            ];
        }
        if (Places::Runs($source))
        {
            if (!Places::IsWindows() && self::IsStatic($source))
            {
                $dir = $tmp . '/import-' . bin2hex(random_bytes(4));
                return [
                    ['label' => "Make $base a runtime", 'argv' => Proc::Script(dirname(__DIR__) . '/bin/fetch-php.php', $source, $dir)],
                    ['label' => 'Add it as a runtime to bundle', 'argv' => [$exe, 'runtime', 'import', "$dir/runtime", ...$named]],
                    ['label' => 'Tidy up', 'argv' => ['rm', '-rf', '--', $dir]],
                ];
            }
            return self::PackSteps($exe, $source, $name);
        }
        throw new \InvalidArgumentException('Import takes a runtime (.tar.gz or folder), a static-php.dev download, or a php program.');
    }

    public static function RemoveSteps(string $exe, string $name): array
    {
        if (!self::ValidName($name))
            throw new \InvalidArgumentException('No such runtime.');
        return [['label' => "phpxe-desktop runtime remove $name", 'argv' => [$exe, 'runtime', 'remove', $name]]];
    }

    /** Starts phpxe-desktop's Static PHP workflow on GitHub (it publishes the "runtimes" release `fetch` downloads). */
    public static function WorkflowSteps(): array
    {
        return [['label' => 'Start the Static PHP workflow on GitHub', 'argv' => ['gh', 'workflow', 'run', 'static-php.yml', '-R', Tool::REPO]]];
    }

    // endregion

    /** A program with no dynamic section (ldd says "not a dynamic executable"): runs anywhere. */
    public static function IsStatic(string $file): bool
    {
        $r = Proc::Run(['ldd', $file], null, 10);
        return str_contains($r['out'], 'not a dynamic executable') || str_contains($r['out'], 'statically linked');
    }

    /** A path from the root of a drive: /… on Linux, C:\… or \\server\… on Windows too (Paths::IsAbsolute). */
    public static function IsAbsolute(string $path): bool
    {
        return Paths::IsAbsolute($path);
    }

    private static function HasRuntimeJson(string $dir): bool
    {
        return is_file("$dir/runtime.json") || glob("$dir/*/runtime.json") !== [];
    }

    private static function TarHasRuntimeJson(string $file): bool
    {
        $r = Proc::Run(['tar', '-tzf', $file], null, 60);
        return (bool)preg_match('~(^|/)runtime\.json$~m', $r['out']);
    }

    private static function DirSize(string $dir): int
    {
        $n = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f)
            $n += $f->isFile() ? $f->getSize() : 0;
        return $n;
    }
}
