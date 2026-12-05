<?php

namespace XeDeveloper;

/**
 * Your signing key: phpxe-desktop's default key file (~/.config/phpxe-desktop/signing.key + .pub), made with
 * `phpxe-desktop key new`. Builds with "Sign it" pass it to `phpxe-desktop build --sign`, which writes <file>.sig.
 * The secret key is never read here: only its public half (.pub) is shown.
 */
final class Signing
{
    /** phpxe-desktop 0.3.0 brought --protect, --sign and `key`. */
    public const SINCE = '0.3.0';

    public static function KeyFile(): string
    {
        $config = getenv('XDG_CONFIG_HOME') ?: (getenv('HOME') ?: '/tmp') . '/.config';
        return rtrim($config, '/') . '/phpxe-desktop/signing.key';
    }

    /** ['key' => path, 'exists' => bool, 'public' => hex|null]. */
    public static function Info(): array
    {
        $key = self::KeyFile();
        $public = trim((string)@file_get_contents(preg_replace('~\.key$~', '.pub', $key)));
        return ['key' => $key, 'exists' => is_file($key), 'public' => preg_match('~^[0-9a-f]{64}$~', $public) ? $public : null];
    }

    /** Makes the key (never over one). Returns Info(). */
    public static function Make(string $exe): array
    {
        if (is_file(self::KeyFile()))
            throw new \InvalidArgumentException('You already have a signing key.');
        $r = Proc::Run([$exe, 'key', 'new'], null, 30);
        if ($r['code'] !== 0)
            throw new \RuntimeException(trim($r['out']) ?: 'phpxe-desktop couldn\'t make a key.');
        return self::Info();
    }

    public static function Supported(?string $version): bool
    {
        return $version !== null && version_compare($version, self::SINCE, '>=');
    }
}
