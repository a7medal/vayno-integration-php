<?php

declare(strict_types=1);

namespace Vayno\Integration\Cli;

/**
 * Where the command finds its key: the environment first, then ~/.vayno/config.json (written by
 * `vayno login`, the same file as the Node command). A key is never accepted as an argument.
 */
final class Config
{
    public static function directory(): string
    {
        return getenv('VAYNO_CONFIG_DIR') ?: (getenv('HOME') ?: getenv('USERPROFILE')) . DIRECTORY_SEPARATOR . '.vayno';
    }

    public static function file(): string
    {
        return self::directory() . DIRECTORY_SEPARATOR . 'config.json';
    }

    /** @return array{apiKey?:string,baseUrl?:string} */
    public static function read(): array
    {
        $value = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;

        return is_array($value) ? $value : [];
    }

    public static function write(array $value): void
    {
        if (!is_dir(self::directory())) {
            mkdir(self::directory(), 0700, true);
        }
        // Readable by the owner only, from the moment it exists (no effect on Windows).
        $previous = umask(0077);
        try {
            file_put_contents(self::file(), json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            @chmod(self::file(), 0600);
        } finally {
            umask($previous);
        }
    }

    public static function clear(): bool
    {
        return is_file(self::file()) && unlink(self::file());
    }

    /** @return array{apiKey:?string,baseUrl:?string,from:string} */
    public static function resolve(): array
    {
        $stored = self::read();
        $environment = getenv('VAYNO_KEY') ?: null;

        return [
            'apiKey' => $environment ?? $stored['apiKey'] ?? null,
            // A stored address belongs to the stored key: a key from the environment is never sent to it.
            'baseUrl' => (getenv('VAYNO_URL') ?: null) ?? ($environment ? null : ($stored['baseUrl'] ?? null)),
            'from' => $environment ? 'env' : (isset($stored['apiKey']) ? 'file' : 'none'),
        ];
    }

    public static function mask(string $key): string
    {
        return substr($key, 0, 12) . '…' . substr($key, -4);
    }
}
