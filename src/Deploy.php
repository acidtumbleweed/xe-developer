<?php

namespace XeDeveloper;

/**
 * xe-deploy, the app that releases projects (acidtumbleweed/xe-deploy): the Release button starts it with the app's
 * folder (`xe-deploy <folder>` opens that project there). It's found where phpxe-desktop installs apps (yours, then
 * everyone's), else as `xe-deploy` on the PATH.
 */
final class Deploy
{
    public const ID = 'com.acidtumbleweed.xedeploy';
    public const MARKET = 'https://github.com/acidtumbleweed/xe-deploy';

    /** Tests set this: the program to start instead of looking. */
    public static ?string $program = null;
    /** Tests set this: fn(array $argv): bool instead of starting anything. */
    public static ?\Closure $starter = null;

    /** The xe-deploy program, or null when it isn't installed. */
    public static function Find(): ?string
    {
        if (self::$program !== null)
            return self::$program;
        $r = \Phpxe\Desktop\Places::Installed(self::ID);
        if ($r !== null && \Phpxe\Desktop\Places::Runs($r['file']))
            return $r['file'];
        return Proc::Which('xe-deploy');
    }

    /** Starts xe-deploy on its own (it outlives xe-developer) at $folder. False when it couldn't. */
    public static function Open(string $folder): bool
    {
        $program = self::Find();
        if ($program === null)
            return false;
        $argv = [$program, $folder];
        if (self::$starter)
            return (self::$starter)($argv);
        return Proc::Detach($argv, $folder);
    }
}
