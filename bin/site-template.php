<?php

/*
 * Writes templates/site.json from templates/site/ (the "phpxe site" template's files, edited there). The built app
 * leaves pages/ folders and *.md files out (phpxe-desktop.json build.exclude), so the template travels as this one
 * file. Run it after changing templates/site/; tests check it's up to date.
 *
 *   php bin/site-template.php
 */

$dir = dirname(__DIR__) . '/templates/site';
$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f)
    if ($f->isFile())
        $files[substr($f->getPathname(), strlen($dir) + 1)] = file_get_contents($f->getPathname());
ksort($files);
file_put_contents(dirname(__DIR__) . '/templates/site.json', json_encode($files, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
echo count($files) . " files in templates/site.json\n";
