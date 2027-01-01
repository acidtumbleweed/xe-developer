<?php

namespace XeDeveloper;

/**
 * GitHub through its own command-line tool (gh): signing in happens in the built-in terminal (gh auth login, then
 * gh auth setup-git so git push/pull use the same sign-in); here: who you are, your repositories, cloning, publishing.
 */
final class GitHub
{
    public const SIGN_IN = 'gh auth login --hostname github.com --git-protocol https --web && gh auth setup-git';
    public const SIGN_OUT = 'gh auth logout --hostname github.com';
    /** The GitHub topic every repository published from here gets: how repositories built with phpxe are found (phpxe's update workflow looks for it, docs/UPDATES.md there). */
    public const TOPIC = 'built-with-phpxe';

    public static function Installed(): bool
    {
        return Proc::Which('gh') !== null;
    }

    /** ['installed', 'signedIn', 'login', 'name', 'avatar', 'url'] */
    public static function Account(Store $store, bool $fresh = false): array
    {
        if (!self::Installed())
            return ['installed' => false, 'signedIn' => false];
        $cached = $store->Get('github_account');
        if (!$fresh && is_array($cached) && time() - (int)($cached['at'] ?? 0) < 300)
            return $cached;
        $r = Proc::Run(['gh', 'api', 'user'], null, 20, ['GH_PROMPT_DISABLED' => '1']);
        $u = $r['code'] === 0 ? json_decode($r['out'], true) : null;
        $out = is_array($u) && isset($u['login'])
            ? ['installed' => true, 'signedIn' => true, 'login' => (string)$u['login'], 'name' => (string)($u['name'] ?? ''), 'avatar' => (string)($u['avatar_url'] ?? ''), 'url' => (string)($u['html_url'] ?? '')]
            : ['installed' => true, 'signedIn' => false, 'problem' => str_contains($r['out'], 'auth login') || str_contains($r['out'], 'not logged') ? '' : trim($r['out'])];
        $out['at'] = time();
        $store->Set('github_account', $out);
        return $out;
    }

    /** Your repositories (and your organisations' you can reach), most recently pushed first. */
    public static function Repos(): array
    {
        $r = Proc::Run(['gh', 'api', '--paginate', 'user/repos?per_page=100&sort=pushed&affiliation=owner,collaborator,organization_member'], null, 60, ['GH_PROMPT_DISABLED' => '1']);
        if ($r['code'] !== 0)
            throw new \RuntimeException(self::Problem($r['out']));
        // --paginate joins the pages' arrays: "][" between them.
        $json = preg_replace('/\]\s*\[/', ',', trim($r['out'])) ?? '';
        $list = json_decode($json, true);
        if (!is_array($list))
            throw new \RuntimeException('GitHub\'s answer couldn\'t be read.');
        $out = [];
        foreach ($list as $repo)
            $out[] = [
                'name' => (string)$repo['full_name'],
                'description' => (string)($repo['description'] ?? ''),
                'private' => (bool)($repo['private'] ?? false),
                'pushed' => substr((string)($repo['pushed_at'] ?? ''), 0, 10),
                'url' => (string)($repo['html_url'] ?? ''),
                'language' => (string)($repo['language'] ?? ''),
                'fork' => (bool)($repo['fork'] ?? false),
                'archived' => (bool)($repo['archived'] ?? false),
            ];
        return $out;
    }

    /** gh's own one-line message ("gh: …"), not the JSON body it prints before it. */
    public static function Problem(string $out): string
    {
        // gh prints the API's JSON body and then its message, sometimes on the same line.
        if (preg_match_all('~(?:^|[}\]\s])gh: ([^\n]+)~', $out, $m))
            return trim(end($m[1]));
        return trim($out) ?: 'GitHub didn\'t answer.';
    }

    /** owner/repo, or a Git address. */
    public static function ValidSource(string $repo): bool
    {
        return (bool)preg_match('~^[\w.\-]+/[\w.\-]+$~', $repo) || (bool)preg_match('#^(https://|git@)[\w.\-@:/~]+$#', $repo);
    }

    public static function CloneSteps(string $repo, string $dest): array
    {
        $repo = trim($repo);
        if (!self::ValidSource($repo))
            throw new \InvalidArgumentException('Give owner/name, or a Git address (https://…).');
        $dest = Paths::Clean($dest);
        if (!Paths::IsAbsolute($dest) || str_contains($dest, "\0") || preg_match('~(^|/)\.\.?(/|$)~', $dest))
            throw new \InvalidArgumentException('Choose where it goes (a full path' . (\Phpxe\Desktop\Places::IsWindows() ? ', like C:\\dev\\name' : ', like /home/you/name') . ').');
        if (!is_dir(dirname($dest)) || !is_writable(dirname($dest)))
            throw new \InvalidArgumentException(dirname($dest) . ' isn\'t there, or isn\'t yours to write in.');
        if (file_exists($dest) && (!is_dir($dest) || count(scandir($dest)) > 2))
            throw new \InvalidArgumentException("$dest already has things in it.");
        $argv = str_contains($repo, ':') || !self::Installed()
            ? ['git', 'clone', str_contains($repo, ':') ? $repo : "https://github.com/$repo.git", $dest]
            : ['gh', 'repo', 'clone', $repo, $dest];
        return [['label' => "Clone $repo", 'argv' => $argv]];
    }

    /**
     * Puts an app on GitHub: a new repository ($name, or organisation/name) from its folder, its commits pushed, and
     * the topic TOPIC on it (gh repo edit, in the folder, where the new remote tells gh which repository).
     */
    public static function PublishSteps(string $root, string $name, bool $private): array
    {
        if (!self::Installed())
            throw new \InvalidArgumentException('Install the GitHub CLI (gh) and sign in first.');
        if (!preg_match('~^(?:[\w.\-]{1,39}/)?[\w.\-]{1,100}$~', $name))
            throw new \InvalidArgumentException('A repository name is letters, digits, ., - and _ (organisation/name for an organisation\'s).');
        if (Git::Run($root, ['rev-parse', '--verify', 'HEAD'])['code'] !== 0)
            throw new \InvalidArgumentException('Make a first commit before publishing.');
        if (Git::Status($root)['remotes'] !== [])
            throw new \InvalidArgumentException('It already has a remote (it\'s published somewhere).');
        return [
            ['label' => "Publish $name on GitHub", 'argv' => ['gh', 'repo', 'create', $name, $private ? '--private' : '--public', '--source', $root, '--remote', 'origin', '--push']],
            ['label' => "Mark $name as built with phpxe (topic " . self::TOPIC . ')', 'argv' => ['gh', 'repo', 'edit', '--add-topic', self::TOPIC], 'cwd' => $root],
        ];
    }
}
