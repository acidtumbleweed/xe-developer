<?php

/**
 * Makes a phpxe-desktop runtime folder (bin/php + runtime.json) from a static PHP: a static-php.dev download URL, a
 * .tar.gz with a php inside, or a php program. `phpxe-desktop runtime import <dir>/runtime` then adds it.
 *
 *   php bin/fetch-php.php <https url | file.tar.gz | php program> <work folder>
 */

[$self, $source, $work] = $argv + [null, null, null];
if (!$source || !$work)
{
    fwrite(STDERR, "Usage: php bin/fetch-php.php <url|file.tar.gz|php> <work folder>\n");
    exit(2);
}

function say(string $s): void
{
    echo $s, "\n";
}

function fail(string $s): never
{
    fwrite(STDERR, "✗ $s\n");
    exit(1);
}

if (!is_dir($work) && !mkdir($work, 0755, true))
    fail("Can't make $work");

$php = null;
if (preg_match('~^https://~', $source))
{
    $file = "$work/" . basename(parse_url($source, PHP_URL_PATH));
    say("Downloading $source");
    if (!extension_loaded('openssl'))
        fail('This PHP has no openssl extension, so it can\'t download over https.');
    $in = @fopen($source, 'rb', false, stream_context_create(['http' => ['follow_location' => 1, 'timeout' => 60, 'user_agent' => 'xe-developer']]));
    if ($in === false)
        fail('It couldn\'t be downloaded: ' . (error_get_last()['message'] ?? 'no answer'));
    $out = fopen($file, 'wb');
    $total = 0;
    $shown = 0;
    while (!feof($in))
    {
        $chunk = fread($in, 1 << 20);
        if ($chunk === false)
            fail('The download stopped.');
        fwrite($out, $chunk);
        $total += strlen($chunk);
        if ($total - $shown >= 5 << 20)
        {
            say(sprintf('  %.0f MB', $total / 1048576));
            $shown = $total;
        }
    }
    fclose($in);
    fclose($out);
    say(sprintf('Downloaded %.1f MB.', $total / 1048576));
    $source = $file;
}

if (is_dir($source))
    $php = is_file("$source/bin/php") ? "$source/bin/php" : (is_file("$source/php") ? "$source/php" : null);
elseif (preg_match('~\.(tar\.gz|tgz)$~', $source))
{
    $unpacked = "$work/unpacked";
    @mkdir($unpacked, 0755, true);
    say('Unpacking ' . basename($source));
    exec('tar -xzf ' . escapeshellarg($source) . ' -C ' . escapeshellarg($unpacked) . ' 2>&1', $o, $code);
    if ($code !== 0)
        fail('That isn\'t a .tar.gz that opens: ' . implode("\n", $o));
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($unpacked, FilesystemIterator::SKIP_DOTS)) as $f)
        if ($f->isFile() && $f->getFilename() === 'php')
        {
            $php = $f->getPathname();
            break;
        }
}
elseif (is_file($source))
    $php = $source;

if ($php === null)
    fail('There\'s no php program in it.');

$dir = "$work/runtime";
@mkdir("$dir/bin", 0755, true);
copy($php, "$dir/bin/php") || fail('Couldn\'t copy php.');
chmod("$dir/bin/php", 0755);

exec(escapeshellarg("$dir/bin/php") . ' -n -r ' . escapeshellarg('echo json_encode([PHP_VERSION, array_map("strtolower", get_loaded_extensions())]);') . ' 2>&1', $o2, $code);
$probe = json_decode(implode('', $o2), true);
if ($code !== 0 || !is_array($probe))
    fail("That PHP doesn't run here:\n" . implode("\n", $o2));
[$version, $extensions] = $probe;

exec('ldd ' . escapeshellarg("$dir/bin/php") . ' 2>&1', $ldd);
$static = (bool)preg_grep('~not a dynamic executable|statically linked~', $ldd);
if (!$static)
    say('Note: this php uses the computer\'s shared libraries; apps bundling it may not start on other computers. "Pack" brings its libraries along.');

$arch = php_uname('m');
file_put_contents("$dir/runtime.json", json_encode(['version' => $version, 'extensions' => $extensions, 'kind' => 'static', 'target' => "$arch-linux"], JSON_PRETTY_PRINT) . "\n");
say("PHP $version with " . count($extensions) . ' extensions: ' . implode(' ', $extensions));
