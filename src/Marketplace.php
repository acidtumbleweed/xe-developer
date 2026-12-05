<?php

namespace XeDeveloper;

/**
 * Where plugins are found: lists anyone can host (https:// JSON in the "phpxe-plugins" format, see README
 * "Plugin marketplace") plus Packagist's phpxe-plugin packages. The sources are the setting `plugin_sources`
 * (DEFAULT_SOURCES while it's unset); Packagist can be switched off (`packagist_source`). What each said is kept in
 * data/cache for FRESH seconds; the default list falls back to the copy in marketplace/plugins.json when it can't be
 * read (offline, or the repository isn't public).
 */
final class Marketplace
{
    public const DEFAULT_SOURCES = ['https://raw.githubusercontent.com/acidtumbleweed/xe-developer/main/marketplace/plugins.json'];
    public const PACKAGIST = 'packagist';
    public const MAX_SOURCES = 12;
    public const FRESH = 3600;
    public const MAX_BYTES = 2_000_000;

    public function __construct(private Store $store, private string $cacheDir)
    {
    }

    /** The list sources (URLs), in order: the first one that lists a plugin wins. */
    public function Sources(): array
    {
        $s = $this->store->Get('plugin_sources');
        return is_array($s) ? array_values(array_filter($s, 'is_string')) : self::DEFAULT_SOURCES;
    }

    public function PackagistOn(): bool
    {
        return $this->store->Get('packagist_source') !== false;
    }

    public function SetPackagist(bool $on): void
    {
        $this->store->Set('packagist_source', $on ? null : false);
    }

    /** Adds a list after checking it reads. Returns what it read. */
    public function AddSource(string $url): array
    {
        $url = trim($url);
        if (!self::ValidUrl($url))
            throw new \InvalidArgumentException('A source is an https:// address of a plugins list (JSON).');
        $sources = $this->Sources();
        if (in_array($url, $sources, true))
            throw new \InvalidArgumentException('That source is already on the list.');
        if (count($sources) >= self::MAX_SOURCES)
            throw new \InvalidArgumentException('That\'s the most sources there can be (' . self::MAX_SOURCES . '): remove one first.');
        $read = $this->Read($url, true);
        if ($read['error'] !== '')
            throw new \InvalidArgumentException($read['error']);
        $sources[] = $url;
        $this->store->Set('plugin_sources', $sources);
        return $read;
    }

    public function RemoveSource(string $url): void
    {
        $this->store->Set('plugin_sources', array_values(array_filter($this->Sources(), fn($s) => $s !== $url)));
    }

    public function MoveSource(string $url, int $by): void
    {
        $s = $this->Sources();
        $i = array_search($url, $s, true);
        if ($i === false)
            return;
        $j = max(0, min(count($s) - 1, $i + $by));
        array_splice($s, $i, 1);
        array_splice($s, $j, 0, [$url]);
        $this->store->Set('plugin_sources', $s);
    }

    public function ResetSources(): void
    {
        $this->store->Set('plugin_sources', null);
        $this->store->Set('packagist_source', null);
    }

    public static function ValidUrl(string $url): bool
    {
        return strlen($url) <= 500 && (bool)preg_match('~^https://[a-z0-9.\-]+(:\d+)?/\S*$~i', $url);
    }

    /**
     * One source: ['url', 'name', 'description', 'homepage', 'plugins', 'error', 'at', 'copy' (read from the bundled
     * copy), 'packagist'].
     */
    public function Read(string $url, bool $fresh = false): array
    {
        if ($url === self::PACKAGIST)
            return $this->ReadPackagist($fresh);
        $cache = $this->cacheDir . '/market-' . sha1($url) . '.json';
        $cached = json_decode((string)@file_get_contents($cache), true);
        if (!$fresh && is_array($cached) && time() - (int)($cached['at'] ?? 0) < self::FRESH)
            return $cached;

        $body = Tool::Fetch($url);
        $out = $body === null ? null : self::Parse($body, $url);
        if ($out === null || $out['error'] !== '')
        {
            $error = $out['error'] ?? 'It couldn\'t be reached.';
            if (in_array($url, self::DEFAULT_SOURCES, true) && is_file(self::Bundled()))
            {
                // The list that comes with xe-developer: always there, even offline.
                $out = self::Parse((string)file_get_contents(self::Bundled()), $url);
                $out['copy'] = true;
            }
            elseif (is_array($cached) && $cached['plugins'])
            {
                $out = $cached; // what it said last time
                $out['error'] = "$error (showing what it listed before)";
            }
            else
                $out = ['url' => $url, 'name' => self::Host($url), 'description' => '', 'homepage' => '', 'plugins' => [], 'error' => $error, 'copy' => false];
        }
        $out['at'] = time();
        @mkdir($this->cacheDir, 0777, true);
        @file_put_contents($cache, json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $out;
    }

    public static function Bundled(): string
    {
        return dirname(__DIR__) . '/marketplace/plugins.json';
    }

    /** A list's JSON, cleaned: plugins that don't look right are left out. */
    public static function Parse(string $body, string $url): array
    {
        $base = ['url' => $url, 'name' => self::Host($url), 'description' => '', 'homepage' => '', 'plugins' => [], 'error' => '', 'copy' => false];
        if (strlen($body) > self::MAX_BYTES)
            return ['error' => 'That list is too big.'] + $base;
        $data = json_decode($body, true);
        if (!is_array($data) || !isset($data['plugins']) || !is_array($data['plugins']))
            return ['error' => 'That isn\'t a plugins list (JSON with a "plugins" list).'] + $base;
        $base['name'] = self::Text($data['name'] ?? '', 60) ?: self::Host($url);
        $base['description'] = self::Text($data['description'] ?? '', 300);
        $base['homepage'] = self::Link($data['homepage'] ?? '');
        $seen = [];
        foreach ($data['plugins'] as $p)
        {
            $clean = is_array($p) ? self::Clean($p) : null;
            if ($clean !== null && !isset($seen[$clean['name']]))
            {
                $seen[$clean['name']] = true;
                $base['plugins'][] = $clean;
            }
        }
        return $base;
    }

    /** One listed plugin, or null when its name or repository isn't right. */
    public static function Clean(array $p): ?array
    {
        $name = strtolower(trim((string)($p['name'] ?? '')));
        if (!Plugins::ValidName($name))
            return null;
        $repository = trim((string)($p['repository'] ?? ''));
        if ($repository !== '' && !preg_match('#^https://[\w.\-]+/[\w.\-/~]+$#', $repository))
            return null;
        $constraint = trim((string)($p['constraint'] ?? ''));
        if ($constraint !== '' && !preg_match('#^[\w.\-^~*<>=|@ ,]{1,60}$#', $constraint))
            $constraint = '';
        $prefix = (string)($p['prefix'] ?? '');
        $components = [];
        foreach (is_array($p['components'] ?? null) ? $p['components'] : [] as $c)
            if (is_string($c) && preg_match('~^[a-z][a-z0-9\-]{0,60}$~', $c))
                $components[] = $c;
        $tags = [];
        foreach (is_array($p['tags'] ?? null) ? $p['tags'] : [] as $t)
            if (is_string($t) && preg_match('~^[a-z0-9][a-z0-9\-]{0,24}$~', $t = strtolower(trim($t))))
                $tags[] = $t;
        $requires = [];
        foreach (is_array($p['requires'] ?? null) ? $p['requires'] : [] as $k => $v)
            if (is_string($k) && is_string($v) && preg_match('~^[\w/\-]{1,40}$~', $k))
                $requires[$k] = self::Text($v, 40);
        return [
            'name' => $name,
            'title' => self::Text($p['title'] ?? '', 60) ?: self::TitleFrom($name),
            'icon' => mb_substr(self::Text($p['icon'] ?? '', 8), 0, 2),
            'description' => self::Text($p['description'] ?? '', 600),
            'repository' => $repository,
            'constraint' => $constraint,
            'homepage' => self::Link($p['homepage'] ?? '') ?: ($repository ?: 'https://packagist.org/packages/' . $name),
            'author' => self::Text($p['author'] ?? '', 60),
            'license' => self::Text($p['license'] ?? '', 30),
            'prefix' => preg_match('~^[a-z][a-z0-9\-]{0,20}$~', $prefix) ? $prefix : '',
            'components' => array_values(array_unique($components)),
            'tags' => array_slice(array_values(array_unique($tags)), 0, 8),
            'requires' => $requires,
            'downloads' => max(0, (int)($p['downloads'] ?? 0)),
        ];
    }

    private function ReadPackagist(bool $fresh): array
    {
        $cached = $this->store->Get('packagist');
        if ($fresh || !is_array($cached) || time() - (int)($cached['at'] ?? 0) > 86400)
        {
            $body = Tool::Fetch(Plugins::PACKAGIST);
            $cached = ['at' => time(), 'body' => $body ?? ($cached['body'] ?? null), 'error' => $body === null ? 'Packagist couldn\'t be reached.' : ''];
            $this->store->Set('packagist', $cached);
        }
        $out = ['url' => self::PACKAGIST, 'name' => 'Packagist', 'description' => 'Every Composer package of type phpxe-plugin.', 'homepage' => 'https://packagist.org/search/?type=phpxe-plugin', 'plugins' => [], 'error' => (string)($cached['error'] ?? ''), 'copy' => false, 'at' => (int)$cached['at'], 'packagist' => true];
        $data = json_decode((string)($cached['body'] ?? ''), true);
        foreach ($data['results'] ?? [] as $r)
            if (is_array($r) && ($p = self::Clean(['name' => $r['name'] ?? '', 'description' => $r['description'] ?? '', 'homepage' => $r['url'] ?? '', 'downloads' => $r['downloads'] ?? 0])) !== null)
                $out['plugins'][] = $p;
        return $out;
    }

    /** Every source as read now (cached), Packagist last. */
    public function ReadAll(bool $fresh = false): array
    {
        $out = [];
        foreach ($this->Sources() as $url)
            $out[] = $this->Read($url, $fresh);
        if ($this->PackagistOn())
            $out[] = $this->Read(self::PACKAGIST, $fresh);
        return $out;
    }

    /** Every plugin once (the first source that lists it wins), each with 'source' and 'sourceUrl'. */
    public function Plugins(bool $fresh = false, ?array $sources = null): array
    {
        $all = [];
        foreach ($sources ?? $this->ReadAll($fresh) as $s)
            foreach ($s['plugins'] as $p)
                $all[$p['name']] ??= $p + ['source' => $s['name'], 'sourceUrl' => $s['url']];
        return array_values($all);
    }

    public function Find(string $name): ?array
    {
        foreach ($this->Plugins() as $p)
            if ($p['name'] === $name)
                return $p;
        return null;
    }

    private static function Text(mixed $v, int $max): string
    {
        $s = trim(preg_replace('~[\x00-\x1f\x7f]+~u', ' ', is_string($v) ? $v : '') ?? '');
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
    }

    private static function Link(mixed $v): string
    {
        return is_string($v) && preg_match('#^https://\S{3,300}$#', $v) ? $v : '';
    }

    private static function Host(string $url): string
    {
        return (string)(parse_url($url, PHP_URL_HOST) ?: $url);
    }

    private static function TitleFrom(string $name): string
    {
        $short = preg_replace('~^phpxe-|-phpxe$~', '', explode('/', $name)[1]);
        return ucwords(str_replace(['-', '_', '.'], ' ', $short));
    }
}
