<?php

namespace XeDeveloper;

/**
 * phpxe-desktop itself, and the other programs making apps needs: where they are, which version, whether a newer
 * phpxe-desktop is out (GitHub's latest release, asked at most once an hour), and the jobs that install or update it.
 */
final class Tool
{
    public const REPO = 'acidtumbleweed/phpxe-desktop';
    public const INSTALLER = 'https://raw.githubusercontent.com/' . self::REPO . '/main/install.sh';
    public const RELEASES = 'https://api.github.com/repos/' . self::REPO . '/releases/latest';
    public const CHECK_EVERY = 3600;

    /** For tests: replaces the HTTP fetch (url => body|null). */
    public static ?\Closure $fetch = null;

    public function __construct(private Store $store)
    {
    }

    /** The phpxe-desktop command: env XEDEV_PHPXE_DESKTOP, else the PATH (with ~/.local/bin). */
    public function Path(): ?string
    {
        $forced = getenv('XEDEV_PHPXE_DESKTOP');
        if ($forced !== false && $forced !== '')
            return is_file($forced) && is_executable($forced) ? $forced : null;
        return Proc::Which('phpxe-desktop');
    }

    /** "0.2.1", or null when it isn't installed (or doesn't answer). */
    public function Version(?string $path = null): ?string
    {
        $path ??= $this->Path();
        if ($path === null)
            return null;
        $r = Proc::Run([$path, 'version'], null, 15);
        return $r['code'] === 0 && preg_match('/phpxe-desktop\s+v?(\d+\.\d+\.\d+[\w.\-]*)/', $r['out'], $m) ? $m[1] : null;
    }

    /**
     * The newest release: ['version', 'tag', 'url', 'published', 'notes'] or ['error' => …]. Cached CHECK_EVERY.
     */
    public function Latest(bool $fresh = false): array
    {
        $cached = $this->store->Get('latest_release');
        if (!$fresh && is_array($cached) && time() - (int)($cached['checked'] ?? 0) < self::CHECK_EVERY)
            return $cached;
        $body = self::Fetch(self::RELEASES);
        $data = $body === null ? null : json_decode($body, true);
        // The API limits how often an address may ask; the releases page (a redirect to the newest tag) doesn't.
        if ((!is_array($data) || empty($data['tag_name'])) && ($tag = self::LatestTagFromPage()) !== null)
            $data = ['tag_name' => $tag, 'html_url' => 'https://github.com/' . self::REPO . '/releases/tag/' . $tag];
        // A private repository answers only someone signed in: the GitHub CLI (gh), when it's there.
        if ((!is_array($data) || empty($data['tag_name'])) && ($viaGh = self::Gh(['api', 'repos/' . self::REPO . '/releases/latest'])) !== null)
            $data = json_decode($viaGh, true) ?: $data;
        if (!is_array($data) || empty($data['tag_name']))
        {
            $message = is_array($data) ? (string)($data['message'] ?? '') : '';
            $result = ['error' => match (true)
            {
                $body === null => 'GitHub couldn\'t be reached.',
                $message === 'Not Found' => 'no release of phpxe-desktop has been published on GitHub yet.',
                str_contains($message, 'rate limit') => 'GitHub is limiting how often it\'s asked: try again in a while.',
                default => 'GitHub said: ' . ($message ?: 'something unexpected'),
            }, 'checked' => time()];
            // Keep the last good answer, marked as old.
            if (is_array($cached) && isset($cached['version']))
                $result = $cached + ['stale' => true, 'error' => $result['error']];
        }
        else
        {
            $result = [
                'version' => ltrim((string)$data['tag_name'], 'v'),
                'tag' => (string)$data['tag_name'],
                'url' => (string)($data['html_url'] ?? ''),
                'published' => substr((string)($data['published_at'] ?? ''), 0, 10),
                'notes' => mb_substr((string)($data['body'] ?? ''), 0, 4000),
                'checked' => time(),
            ];
        }
        $this->store->Set('latest_release', $result);
        return $result;
    }

    /** Everything the home page shows about phpxe-desktop. */
    public function Status(bool $fresh = false): array
    {
        $path = $this->Path();
        $version = $this->Version($path);
        $latest = $this->Latest($fresh);
        $newer = $version !== null && isset($latest['version']) && version_compare($latest['version'], $version, '>');
        return [
            'installed' => $path !== null && $version !== null,
            'path' => $path,
            'version' => $version,
            'latest' => $latest,
            'updateAvailable' => $newer,
            'system' => $path !== null && str_starts_with($path, '/usr/'),
        ];
    }

    /** php, composer, git (and setsid, for jobs): what's there and which version. */
    public static function Requirements(): array
    {
        $out = [];
        $checks = [
            'php' => ['PHP', ['--version'], '/PHP (\d+\.\d+\.\d+)/', 'Runs your apps while you work on them and installs their packages.'],
            'composer' => ['Composer', ['--version', '--no-ansi'], '/Composer (?:version )?(\d+\.\d+\.\d+)/', 'Installs phpxe, plugins and every app\'s packages.'],
            'git' => ['Git', ['--version'], '/git version (\d+\.\d+\.\d+)/', 'Fetches xepress for a new xepress app.'],
            'gh' => ['GitHub CLI (gh)', ['--version'], '/gh version (\d+\.\d+\.\d+)/', 'Optional: signed in (gh auth login), it reaches private repositories, like phpxe-desktop\'s while it is private.'],
        ];
        foreach ($checks as $cmd => [$label, $args, $re, $why])
        {
            $path = Proc::Which($cmd);
            $version = null;
            if ($path !== null)
            {
                $r = Proc::Run([$path, ...$args], null, 20);
                $version = preg_match($re, $r['out'], $m) ? $m[1] : null;
            }
            $out[] = ['key' => $cmd, 'label' => $label, 'path' => $path, 'version' => $version, 'ok' => $path !== null, 'why' => $why, 'optional' => $cmd === 'gh'];
        }
        return $out;
    }

    /** Steps for a job that downloads install.sh and runs it (it installs into ~/.local/bin). */
    public function InstallSteps(string $tmpDir): array
    {
        $script = self::Fetch(self::INSTALLER);
        if ($script === null || !str_starts_with($script, '#!'))
            $script = self::Gh(['api', '-H', 'Accept: application/vnd.github.raw', 'repos/' . self::REPO . '/contents/install.sh']);
        if ($script === null || !str_starts_with($script, '#!'))
            throw new \RuntimeException('The installer couldn\'t be downloaded from GitHub.');
        @mkdir($tmpDir, 0775, true);
        $file = "$tmpDir/install-phpxe-desktop.sh";
        file_put_contents($file, $script);
        return [['label' => 'Install phpxe-desktop (install.sh from GitHub)', 'argv' => ['bash', $file]]];
    }

    public function UpdateSteps(bool $force = false): array
    {
        $path = $this->Path() ?? throw new \RuntimeException('phpxe-desktop isn\'t installed yet.');
        if (str_starts_with($path, '/usr/'))
            throw new \RuntimeException("phpxe-desktop is installed for everyone ($path): update it in a terminal with sudo phpxe-desktop update.");
        return [['label' => 'phpxe-desktop update', 'argv' => array_values(array_filter([$path, 'update', $force ? '--force' : null]))]];
    }

    /** Output of the GitHub CLI (signed in as you), or null when it isn't installed, isn't signed in, or fails. */
    public static function Gh(array $args): ?string
    {
        if (self::$fetch || Proc::Which('gh') === null)
            return null;
        $r = Proc::Run(['gh', ...$args], null, 30);
        return $r['code'] === 0 ? $r['out'] : null;
    }

    /** github.com/<repo>/releases/latest redirects to …/releases/tag/<tag>: the tag, without the API. */
    public static function LatestTagFromPage(): ?string
    {
        if (self::$fetch)
            return null;
        $ctx = stream_context_create(['http' => ['method' => 'HEAD', 'follow_location' => 0, 'timeout' => 15, 'header' => "User-Agent: xe-developer\r\n", 'ignore_errors' => true]]);
        $headers = @get_headers('https://github.com/' . self::REPO . '/releases/latest', true, $ctx);
        $location = is_array($headers) ? ($headers['Location'] ?? $headers['location'] ?? null) : null;
        $location = is_array($location) ? end($location) : $location;
        return is_string($location) && preg_match('~/releases/tag/(v?\d+\.\d+\.\d+[\w.\-]*)$~', $location, $m) ? $m[1] : null;
    }

    public static function Fetch(string $url): ?string
    {
        if (self::$fetch)
            return (self::$fetch)($url);
        $ctx = stream_context_create(['http' => [
            'timeout' => 15,
            'header' => "User-Agent: xe-developer\r\nAccept: application/vnd.github+json\r\n",
            'ignore_errors' => true,
        ]]);
        $body = @file_get_contents($url, false, $ctx);
        return $body === false ? null : $body;
    }
}
