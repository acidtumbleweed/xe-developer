<?php

namespace XeDeveloper;

use Phpxe\Desktop\Places;

/**
 * Paths people type or pick (where an app goes, where a clone goes, a built file): whether one is full on this
 * system, and one way of writing them. Windows takes forward slashes everywhere PHP and git do, so a path is
 * kept with them (C:/dev/app): the rest of the code joins and checks paths with '/' alone.
 */
final class Paths
{
    /** From the root of a drive: /… anywhere; on Windows also C:\…, C:/… and \\server\share. */
    public static function IsAbsolute(string $path, ?bool $windows = null): bool
    {
        $windows ??= Places::IsWindows();
        $path = $windows ? str_replace('\\', '/', $path) : $path;
        return str_starts_with($path, '/') || $windows && (bool)preg_match('~^[A-Za-z]:(/|$)~', $path);
    }

    /** Trimmed, forward slashes (on Windows), no trailing slash: except a root (/ or C:/), which keeps it. */
    public static function Clean(string $path, ?bool $windows = null): string
    {
        $windows ??= Places::IsWindows();
        $path = trim($path);
        if ($windows)
            $path = str_replace('\\', '/', $path);
        $bare = rtrim($path, '/');
        if ($bare === '' && $path !== '')
            return '/';
        return $windows && preg_match('~^[A-Za-z]:$~', $bare) ? "$bare/" : $bare;
    }

    /**
     * A Windows path without the "verbatim" prefix a canonical path carries there: \\?\C:\x is C:\x, \\?\UNC\s\share
     * is \\s\share (phpxe-desktop launchers before 0.5.36 wrote runtimes.json's php paths that way; PHP can't open
     * them). Anything else is returned as it is.
     */
    public static function Plain(string $path): string
    {
        if (str_starts_with($path, '\\\\?\\UNC\\'))
            return '\\\\' . substr($path, 8);
        return str_starts_with($path, '\\\\?\\') ? substr($path, 4) : $path;
    }

    /** Your home folder, written like the other paths here (C:/Users/you on Windows). */
    public static function Home(): string
    {
        return self::Clean(Places::Home());
    }
}
