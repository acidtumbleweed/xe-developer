<?php

/**
 * Readies an app for releases: the GitHub release workflow, bin/release.sh and the phpxe update workflow it lacks,
 * and build.protect "pack" in its manifest (Projects::AddReleaseFiles). The last step of the "new app" job; the app
 * page's "Add release files" does the same at once.
 *
 *   php bin/release-files.php <app folder>
 */

$folder = $argv[1] ?? '';
if ($folder === '')
{
    fwrite(STDERR, "Usage: php bin/release-files.php <app folder>\n");
    exit(2);
}
require dirname(__DIR__) . '/vendor/autoload.php';
try
{
    foreach (\XeDeveloper\Projects::AddReleaseFiles($folder) as $line)
        echo $line, "\n";
}
catch (\Throwable $e)
{
    fwrite(STDERR, "✗ {$e->getMessage()}\n");
    exit(1);
}
