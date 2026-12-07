<?php

namespace XeDeveloper;

/**
 * phpxe plugins in an app: Composer packages of type "phpxe-plugin" (components with a prefix, like phpxe-bulma's
 * <bulma-button>). Installed ones come from vendor/composer/installed.json and each plugin's phpxe.json; the catalogue
 * comes from the Marketplace (its sources and Packagist). Adding and removing are Composer jobs (dev dependencies:
 * phpxe build bundles what a plugin needs at runtime, so they're never needed in production).
 */
final class Plugins
{
    public const PACKAGIST = 'https://packagist.org/search.json?type=phpxe-plugin&per_page=50';

    /** @return list<array{name, version, description, prefix, components: list<string>, direct: bool, dev: bool, path}> */
    public static function Installed(string $root): array
    {
        $installed = self::InstalledJson($root);
        $composer = is_file("$root/composer.json") ? (json_decode((string)file_get_contents("$root/composer.json"), true) ?: []) : [];
        $out = [];
        foreach ($installed as $p)
        {
            if (($p['type'] ?? '') !== 'phpxe-plugin')
                continue;
            $name = (string)$p['name'];
            $dir = self::PackageDir($root, $p);
            $config = $dir !== null ? self::Config($dir, $p) : [];
            $prefix = (string)($config['prefix'] ?? '');
            $components = [];
            if ($dir !== null && isset($config['componentDirectory']) && is_dir("$dir/{$config['componentDirectory']}"))
            {
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$dir/{$config['componentDirectory']}", \FilesystemIterator::SKIP_DOTS));
                foreach ($it as $f)
                    if ($f->getExtension() === 'html')
                        $components[] = $prefix . $f->getBasename('.html');
            }
            foreach (array_keys($config['components'] ?? []) as $c)
                $components[] = $prefix . $c;
            $components = array_values(array_unique($components));
            sort($components);
            $out[] = [
                'name' => $name,
                'version' => (string)($p['pretty_version'] ?? $p['version'] ?? ''),
                'description' => (string)($p['description'] ?? ''),
                'prefix' => $prefix,
                'components' => $components,
                'direct' => isset($composer['require'][$name]) || isset($composer['require-dev'][$name]),
                'dev' => isset($composer['require-dev'][$name]),
                'path' => $dir,
                'homepage' => (string)($p['homepage'] ?? ($p['source']['url'] ?? '')),
            ];
        }
        usort($out, fn($a, $b) => strcmp($a['name'], $b['name']));
        return $out;
    }

    /** The marketplace's plugins, each marked with whether this app has it. */
    public static function Catalogue(string $root, array $plugins): array
    {
        $have = array_column(self::Installed($root), null, 'name');
        foreach ($plugins as &$p)
            $p['installed'] = isset($have[$p['name']]);
        unset($p);
        return $plugins;
    }

    public static function ValidName(string $name): bool
    {
        return (bool)preg_match('~^[a-z0-9]([_.\-]?[a-z0-9]+)*/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$~', $name);
    }

    /**
     * The steps that add a plugin: a VCS repository first when it comes from a Git URL (or is a known GitHub one),
     * then composer require --dev, then the app's build (so its components are ready).
     */
    public static function AddSteps(array $project, string $name, ?string $repository = null, ?string $constraint = null): array
    {
        if (!self::ValidName($name))
            throw new \InvalidArgumentException('A package name looks like vendor/name.');
        $repository = $repository !== null && trim($repository) !== '' ? trim($repository) : null;
        $constraint = $constraint !== null && trim($constraint) !== '' ? trim($constraint) : ($repository ? 'dev-main' : null);
        if ($repository !== null && !preg_match('#^(https://|git@)[\w.\-@:/~]+$#', $repository))
            throw new \InvalidArgumentException('The repository is a https:// (or git@) Git address.');
        if ($constraint !== null && !preg_match('#^[\w.\-^~*<>=|@ ,]+$#', $constraint))
            throw new \InvalidArgumentException('That version constraint doesn\'t look right.');
        $root = $project['path'];
        $steps = [];
        if ($repository !== null && !self::HasRepository($root, $repository))
            $steps[] = ['label' => "Add the repository $repository", 'argv' => ['composer', 'config', 'repositories.' . str_replace('/', '-', $name), 'vcs', $repository], 'cwd' => $root];
        $steps[] = ['label' => "composer require --dev $name", 'argv' => ['composer', 'require', '--dev', '--no-progress', $constraint ? "$name:$constraint" : $name], 'cwd' => $root];
        return [...$steps, ...self::BuildSteps($project)];
    }

    public static function RemoveSteps(array $project, string $name): array
    {
        if (!self::ValidName($name))
            throw new \InvalidArgumentException('A package name looks like vendor/name.');
        $composer = json_decode((string)@file_get_contents($project['path'] . '/composer.json'), true) ?: [];
        $dev = isset($composer['require-dev'][$name]);
        if (!$dev && !isset($composer['require'][$name]))
            throw new \InvalidArgumentException("$name isn't in this app's composer.json (another package brings it in).");
        return [
            ['label' => "composer remove $name", 'argv' => array_values(array_filter(['composer', 'remove', $dev ? '--dev' : null, '--no-progress', $name])), 'cwd' => $project['path']],
            ...self::BuildSteps($project),
        ];
    }

    /** The app's build commands as job steps (php → your PHP). */
    public static function BuildSteps(array $project): array
    {
        $steps = [];
        foreach (Projects::BuildCommands($project) as $argv)
        {
            if (($argv[0] ?? '') === 'php')
                array_splice($argv, 0, 1, Proc::AppPhp());
            $steps[] = ['label' => 'Build: ' . implode(' ', array_map('basename', array_slice($argv, 0, 2))) . ' ' . implode(' ', array_slice($argv, 2)), 'argv' => $argv, 'cwd' => $project['app'] ?? $project['path']];
        }
        return $steps;
    }

    private static function HasRepository(string $root, string $url): bool
    {
        $composer = json_decode((string)@file_get_contents("$root/composer.json"), true) ?: [];
        foreach ($composer['repositories'] ?? [] as $r)
            if (is_array($r) && rtrim((string)($r['url'] ?? ''), '/') === rtrim($url, '/'))
                return true;
        return false;
    }

    private static function InstalledJson(string $root): array
    {
        $data = json_decode((string)@file_get_contents("$root/vendor/composer/installed.json"), true);
        return is_array($data) ? ($data['packages'] ?? $data) : [];
    }

    private static function PackageDir(string $root, array $p): ?string
    {
        $dir = isset($p['install-path']) ? realpath("$root/vendor/composer/" . $p['install-path']) : realpath("$root/vendor/" . $p['name']);
        return $dir === false ? null : $dir;
    }

    private static function Config(string $dir, array $p): array
    {
        $file = $p['extra']['phpxe'] ?? 'phpxe.json';
        $config = json_decode((string)@file_get_contents("$dir/$file"), true);
        return is_array($config) ? $config : [];
    }
}
