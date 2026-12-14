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
     * then composer require (--dev unless it's a library the app needs at runtime), then the app's build (so its
     * components are ready).
     */
    public static function AddSteps(array $project, string $name, ?string $repository = null, ?string $constraint = null, bool $dev = true): array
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
        $steps[] = ['label' => 'composer require ' . ($dev ? '--dev ' : '') . $name, 'argv' => array_values(array_filter(['composer', 'require', $dev ? '--dev' : null, '--no-progress', $constraint ? "$name:$constraint" : $name])), 'cwd' => $root];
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

    /**
     * Every Composer package the app has (any type), by name: [version, direct, dev]. Libraries from the marketplace
     * aren't always phpxe plugins, so "is it in this app" asks here.
     */
    public static function Packages(string $root): array
    {
        $composer = json_decode((string)@file_get_contents("$root/composer.json"), true) ?: [];
        $out = [];
        foreach (self::InstalledJson($root) as $p)
            if (isset($p['name']))
                $out[(string)$p['name']] = [
                    'version' => (string)($p['pretty_version'] ?? $p['version'] ?? ''),
                    'direct' => isset($composer['require'][$p['name']]) || isset($composer['require-dev'][$p['name']]),
                    'dev' => isset($composer['require-dev'][$p['name']]),
                ];
        return $out;
    }

    /** The other apps a phpxe-desktop app requires (its manifest's `requires`, app ids only): id => version range. */
    public static function Services(string $root): array
    {
        $manifest = json_decode((string)@file_get_contents("$root/phpxe-desktop.json"), true);
        $out = [];
        foreach (is_array($manifest['requires'] ?? null) ? $manifest['requires'] : [] as $id => $range)
            if (is_string($id) && Marketplace::ValidAppId($id))
                $out[$id] = (string)$range;
        return $out;
    }

    /**
     * Makes a phpxe-desktop app require a service app (manifest `requires`: phpxe-desktop's doctor and the stores
     * then say when it's missing) and, when the listing has a PHP client, puts it in lib/ unless the app already has
     * a file of that name. Returns what was done, for the message.
     */
    public static function AddService(string $root, array $listing): string
    {
        $file = "$root/phpxe-desktop.json";
        // Objects, not arrays: an empty {} in the manifest must stay an object when it's written back.
        $manifest = is_file($file) ? json_decode((string)file_get_contents($file)) : null;
        if (!$manifest instanceof \stdClass)
            throw new \InvalidArgumentException('Only a phpxe-desktop app (with a phpxe-desktop.json) can use a desktop service.');
        if (($manifest->id ?? '') === $listing['name'])
            throw new \InvalidArgumentException('That\'s this app.');
        if (!(($manifest->requires ?? null) instanceof \stdClass))
            $manifest->requires = new \stdClass();
        $range = $listing['constraint'] !== '' ? $listing['constraint'] : '*';
        $manifest->requires->{$listing['name']} = $range;
        self::WriteManifest($file, $manifest);
        $done = "{$listing['title']} is in phpxe-desktop.json's requires ($range).";
        if ($listing['client'] !== '')
        {
            $have = self::FindFile($root, $listing['clientName']);
            if ($have !== null)
                $done .= " It already has $have.";
            else
            {
                $body = Tool::Fetch($listing['client']);
                if ($body === null || !str_starts_with(ltrim($body), '<?php'))
                    $done .= " Its client couldn't be downloaded: copy it from {$listing['client']}.";
                else
                {
                    @mkdir("$root/lib", 0777, true);
                    file_put_contents("$root/lib/{$listing['clientName']}", $body);
                    $done .= " Its client is in lib/{$listing['clientName']}.";
                }
            }
        }
        return $done;
    }

    /** Takes a service out of the manifest's `requires` (its client file stays: the app's code may use it). */
    public static function RemoveService(string $root, string $id): void
    {
        $file = "$root/phpxe-desktop.json";
        $manifest = json_decode((string)@file_get_contents($file));
        if (!$manifest instanceof \stdClass || !(($manifest->requires ?? null) instanceof \stdClass) || !property_exists($manifest->requires, $id))
            throw new \InvalidArgumentException("This app doesn't require $id.");
        unset($manifest->requires->$id);
        if (!get_object_vars($manifest->requires))
            unset($manifest->requires);
        self::WriteManifest($file, $manifest);
    }

    private static function WriteManifest(string $file, \stdClass $manifest): void
    {
        $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        file_put_contents($file, $json . "\n");
    }

    /** A file of this name in the app's own code (not vendor/, build/ or node_modules/), relative, or null. */
    private static function FindFile(string $root, string $name): ?string
    {
        foreach (['lib', 'src', 'client', 'app'] as $dir)
        {
            if (!is_dir("$root/$dir"))
                continue;
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$dir", \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f)
                if ($f->getFilename() === $name)
                    return substr($f->getPathname(), strlen($root) + 1);
        }
        return null;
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
