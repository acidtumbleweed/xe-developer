<?php

/*
 * Refreshes knowledge/: what the assistant knows about phpxe and phpxe-desktop. A developer script (not a Command,
 * never run by the app): the READMEs go into every request's instructions, the guides' chapters are what its `docs`
 * look-up searches. knowledge/foundation.txt is written by hand and left alone.
 *
 *   php bin/knowledge.php [--phpxe=../phpxe] [--desktop=../phpxe-desktop] [--phpxe-guide=../xepress/content/phpxe-guide]
 *
 * Run it after phpxe or phpxe-desktop change, then commit knowledge/.
 */

$root = dirname(__DIR__);
$opts = getopt('', ['phpxe:', 'desktop:', 'phpxe-guide:']);
$phpxe = rtrim($opts['phpxe'] ?? "$root/../phpxe", '/');
$desktop = rtrim($opts['desktop'] ?? "$root/../phpxe-desktop", '/');
$sources = [
    'phpxe' => ['readme' => "$phpxe/README.md", 'guide' => rtrim($opts['phpxe-guide'] ?? "$root/../xepress/content/phpxe-guide", '/'), 'repo' => $phpxe],
    'phpxe-desktop' => ['readme' => "$desktop/README.md", 'guide' => "$desktop/guide", 'repo' => $desktop],
];

function commit_of(string $repo): string
{
    $head = @file_get_contents("$repo/.git/HEAD");
    if ($head === false)
        return '';
    $head = trim($head);
    if (str_starts_with($head, 'ref: '))
    {
        $ref = substr($head, 5);
        $hash = @file_get_contents("$repo/.git/$ref");
        if ($hash === false && is_file("$repo/.git/packed-refs") && preg_match('/^([0-9a-f]{40}) ' . preg_quote($ref, '/') . '$/m', (string)file_get_contents("$repo/.git/packed-refs"), $m))
            $hash = $m[1];
        return substr(trim((string)$hash), 0, 12);
    }
    return substr($head, 0, 12);
}

$index = [];
foreach ($sources as $name => $s)
{
    foreach ([$s['readme'], "{$s['guide']}/content.json"] as $f)
        if (!is_file($f))
        {
            fwrite(STDERR, "Missing $f (see the options at the top of this script).\n");
            exit(1);
        }
    $dir = "$root/knowledge/$name";
    @mkdir($dir, 0775, true);
    foreach (scandir($dir) ?: [] as $old)
        if (str_ends_with($old, '.txt'))
            unlink("$dir/$old");
    file_put_contents("$dir/README.txt", (string)file_get_contents($s['readme']));
    $pack = json_decode((string)file_get_contents("{$s['guide']}/content.json"), true);
    $categories = [];
    foreach ($pack['categories'] ?? [] as $c)
        $categories[$c['slug']] = $c['name'] ?? $c['title'] ?? $c['slug'];
    $chapters = [];
    foreach ($pack['articles'] ?? [] as $a)
    {
        $file = "{$s['guide']}/" . $a['file'];
        if (!preg_match('/^[a-z0-9\-]+$/', $a['slug']) || !is_file($file))
            continue;
        // Links between chapters become their look-up names; pictures aren't shipped.
        $body = preg_replace('/\]\(article:([a-z0-9\-]+)\)/', '](chapter $1)', (string)file_get_contents($file));
        $body = preg_replace('/!\[([^\]]*)\]\(media:[^)]*\)/', '[picture: $1]', $body);
        file_put_contents("$dir/{$a['slug']}.txt", "# {$a['title']}\n\n{$a['excerpt']}\n\n" . trim($body) . "\n");
        $chapters[] = ['slug' => $a['slug'], 'title' => $a['title'], 'part' => $categories[$a['category'] ?? ''] ?? '', 'about' => $a['excerpt']];
    }
    $index[$name] = ['commit' => commit_of($s['repo']), 'chapters' => $chapters];
    echo "$name: README + " . count($chapters) . " chapters (" . ($index[$name]['commit'] ?: 'no commit') . ")\n";
}
file_put_contents("$root/knowledge/index.json", json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
