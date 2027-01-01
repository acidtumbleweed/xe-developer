<?php

namespace XeDeveloper;

/**
 * An app of yours installed on this computer from its folder, the way xe-market installs one: built (Build options),
 * then `<file> --install` (a console app: `--phpxe-install`), so it's in your applications menu or on your PATH and
 * runs like any app, no release needed. phpxe-desktop records every install in installed.json (apps/<id>/ under
 * your data folder, /opt/phpxe-desktop/<id>/ for everyone); we add a record of our own per app folder (setting
 * install:<path>: the version, the commit and when), so the page can tell an install made here from one xe-market
 * made (its settings say `from`) or one made by hand.
 *
 * - Update = a new build installed over the old one: phpxe-desktop replaces the file and keeps the app's data.
 * - Reinstall = `--uninstall --purge` of the installed copy first: its data and cache go too, then a fresh install.
 * - An app xe-market installed is left alone: its updates come from there (and it checks signatures we'd skip), so
 *   installing it from here is refused; Run tries the folder's code without touching that install. An app installed
 *   for everyone (sudo) is refused too.
 */
final class Installs
{
    public const BY = ['here', 'market', 'other'];
    public const HOWS = ['install', 'update', 'reinstall', 'uninstall'];
    /** xe-market's id: its settings file is in its data folder. */
    public const MARKET = 'com.acidtumbleweed.xemarket';

    /** Where phpxe-desktop keeps your installs' records (its install.rs; `Places::AppsDir`: ~/.local/share/phpxe-desktop/apps, %LOCALAPPDATA%\phpxe-desktop\apps). */
    public static function AppsDir(): string
    {
        return \Phpxe\Desktop\Places::AppsDir();
    }

    /** phpxe-desktop's record of an installed app (yours first, then everyone's), or null. */
    public static function Record(string $id): ?array
    {
        if (!preg_match('~^[a-z][a-z0-9]*(\.[a-z0-9]+)+$~i', $id))
            return null;
        $everyone = \Phpxe\Desktop\Places::AppsDir(true);
        foreach ([self::AppsDir() . "/$id/installed.json", "$everyone/$id/installed.json"] as $json)
        {
            $r = json_decode((string)@file_get_contents($json), true);
            if (is_array($r) && ($r['id'] ?? null) === $id && is_string($r['file'] ?? null))
                return [
                    'version' => (string)($r['version'] ?? ''),
                    'file' => $r['file'],
                    'system' => !empty($r['system']) || str_starts_with($json, $everyone),
                    'kind' => ($r['kind'] ?? 'window') === 'console' ? 'console' : 'window',
                    'command' => is_string($r['command'] ?? null) && $r['command'] !== '' ? $r['command'] : basename($r['file']),
                    'present' => is_file($r['file']),
                ];
        }
        return null;
    }

    /** Whether xe-market installed this app: it records what came from where (`from`, by id) in its settings. */
    public static function FromMarket(string $id): bool
    {
        $data = \Phpxe\Desktop\Places::DataRoot();
        $s = json_decode((string)@file_get_contents("$data/" . self::MARKET . '/settings.json'), true);
        return is_array($s) && is_array($s['from'] ?? null) && isset($s['from'][$id]);
    }

    /**
     * How a desktop app stands on this computer (null for a site or a source):
     * installed (bool), by (here | market | other | null), version (installed), system, command, kind,
     * ours (our record: version, commit, at, or null), manifestVersion, changed (since our record: commits ahead,
     * uncommitted changes, or another version in the manifest), changes (words for the page), can (the HOWS allowed).
     */
    public static function State(Store $store, array $project): ?array
    {
        if (!empty($project['site']) || !empty($project['source']) || empty($project['id']))
            return null;
        $record = self::Record($project['id']);
        $ours = $store->Get('install:' . $project['path']);
        $ours = is_array($ours) && isset($ours['version']) ? $ours : null;
        $by = null;
        if ($record !== null)
            $by = self::FromMarket($project['id']) ? 'market' : ($ours !== null ? 'here' : 'other');
        $changes = [];
        if ($record !== null && $by !== 'market')
        {
            $manifestVersion = (string)($project['version'] ?? '');
            if ($manifestVersion !== '' && $manifestVersion !== $record['version'])
                $changes[] = "the manifest says $manifestVersion now (installed: {$record['version']})";
            if ($ours !== null && !empty($ours['commit']) && Git::IsRepo($project['path']))
            {
                $n = Git::Run($project['path'], ['rev-list', '--count', "{$ours['commit']}..HEAD"], 10);
                if ($n['code'] === 0 && (int)trim($n['out']) > 0)
                    $changes[] = (int)trim($n['out']) . ' commit' . ((int)trim($n['out']) === 1 ? '' : 's') . ' since it was installed';
                elseif ($n['code'] !== 0)
                    $changes[] = 'the commit it was installed from (' . substr($ours['commit'], 0, 7) . ') isn\'t in this repository any more';
                if (Git::Sync($project['path'])['changed'] ?? false)
                    $changes[] = 'uncommitted changes';
            }
        }
        $can = [];
        if ($record === null)
            $can = ['install'];
        elseif ($by !== 'market' && !$record['system'])
            $can = ['update', 'reinstall', 'uninstall'];
        return [
            'installed' => $record !== null,
            'by' => $by,
            'version' => $record['version'] ?? '',
            'system' => $record['system'] ?? false,
            'command' => $record['command'] ?? $project['command'],
            'kind' => $record['kind'] ?? ($project['console'] ? 'console' : 'window'),
            'file' => $record['file'] ?? '',
            'ours' => $ours,
            'manifestVersion' => (string)($project['version'] ?? ''),
            'changed' => $changes !== [],
            'changes' => $changes,
            'can' => $can,
        ];
    }

    /** Why an install, update, reinstall or uninstall from here is refused, or null when it may go ahead. */
    public static function Refusal(array $state, string $how): ?string
    {
        if (!in_array($how, self::HOWS, true))
            return 'Install, update, reinstall or uninstall.';
        if ($state['by'] === 'market')
            return 'This app is installed from xe-market, so its updates come from there (it checks the publisher\'s signature too). Nothing here changes that install: to try the code in this folder, use ▶ Run.';
        if ($state['installed'] && $state['system'])
            return 'This app is installed for everyone on this computer (' . (\Phpxe\Desktop\Places::IsWindows() ? 'as administrator' : 'sudo') . '): it isn\'t changed from here.';
        if ($how === 'install' && $state['installed'])
            return 'It\'s installed already: Update (keeps its data) or Reinstall (starts it fresh).';
        if ($how !== 'install' && !$state['installed'])
            return 'It isn\'t installed on this computer yet: Install.';
        return null;
    }

    /**
     * The uninstall of the installed copy, as a job step: `<installed file> --uninstall [--purge]` (console apps:
     * `--phpxe-uninstall [--phpxe-purge]`). With purge, its data and cache go too.
     */
    public static function UninstallStep(array $state, bool $purge): array
    {
        $console = $state['kind'] === 'console';
        $argv = [$state['file'], $console ? '--phpxe-uninstall' : '--uninstall'];
        if ($purge)
            $argv[] = $console ? '--phpxe-purge' : '--purge';
        return ['label' => $purge ? 'Uninstall it, with its data and cache' : 'Uninstall it (its data stays)', 'argv' => $argv];
    }

    /** The install of a built file, as a job step (the label says what it adds). */
    public static function InstallStep(array $project, array $o): array
    {
        return ['label' => $project['console'] ? "Install it (the {$project['command']} command)" : 'Install it (your applications menu)', 'argv' => Projects::InstallArgv($project, $o)];
    }

    /** What the job records when it has worked (meta `then.install`): this folder, its id, version and commit now. */
    public static function Then(array $project, string $how): array
    {
        $commit = Git::IsRepo($project['path']) ? trim(Git::Run($project['path'], ['rev-parse', 'HEAD'], 10)['out']) : '';
        return ['path' => $project['path'], 'id' => $project['id'], 'version' => (string)($project['version'] ?? ''), 'commit' => preg_match('/^[0-9a-f]{40}$/', $commit) ? $commit : '', 'how' => $how];
    }

    /**
     * A finished job's `then.install` written down (once per job): ours (install, update, reinstall), or forgotten
     * (uninstall). The page reads the job when it polls, so this runs then, like a new app joining the list.
     */
    public static function Remember(Store $store, array $then, string $job): void
    {
        if (!is_string($then['path'] ?? null) || $then['path'] === '')
            return;
        $key = 'install:' . $then['path'];
        if (($then['how'] ?? '') === 'uninstall')
            $store->Set($key, null);
        elseif ((($was = $store->Get($key))['job'] ?? null) !== $job)
            $store->Set($key, ['id' => (string)($then['id'] ?? ''), 'version' => (string)($then['version'] ?? ''), 'commit' => (string)($then['commit'] ?? ''), 'at' => time(), 'job' => $job]);
    }
}
