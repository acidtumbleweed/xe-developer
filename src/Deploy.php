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
        $data = getenv('XDG_DATA_HOME') ?: rtrim((string)getenv('HOME'), '/') . '/.local/share';
        foreach (["$data/phpxe-desktop/apps/" . self::ID, '/opt/phpxe-desktop/' . self::ID] as $dir)
        {
            $r = json_decode((string)@file_get_contents("$dir/installed.json"), true);
            if (is_string($r['file'] ?? null) && is_file($r['file']) && is_executable($r['file']))
                return $r['file'];
        }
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
        $setsid = Proc::Which('setsid');
        $null = ['file', '/dev/null', 'r'];
        $p = @proc_open($setsid ? [$setsid, '-f', ...$argv] : $argv, [0 => $null, 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $folder, Proc::Env());
        if (!is_resource($p))
            return false;
        if ($setsid)
            proc_close($p);
        return true;
    }
}
