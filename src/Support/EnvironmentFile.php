<?php

namespace App\Support;

use RuntimeException;

/** Short-lived, process-local read set. Never retain file contents between commands. */
final class EnvironmentFile
{
    /** @var array<string, string|null>|null */
    private static ?array $observed = null;

    private static ?string $lock = null;

    /** @var array<string, true> */
    private static array $conflicts = [];

    public static function locked(string $path, callable $callback): mixed
    {
        if (self::$lock === $path) {
            return $callback();
        }
        if (self::$lock !== null || is_link($path)) {
            throw new RuntimeException('Conflicting environment lock.');
        }
        self::directory(dirname($path));
        $handle = @fopen($path, 'c+b');
        if (! $handle) {
            throw new RuntimeException('Cannot open environment lock.');
        }
        try {
            if (! flock($handle, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Another environment operation is running.');
            }
            self::$lock = $path;
            self::$observed = [];

            return $callback();
        } finally {
            self::$lock = self::$observed = null;
            self::$conflicts = [];
            fclose($handle);
        }
    }

    public static function directory(string $path): void
    {
        if (is_link($path) || (! is_dir($path) && ! @mkdir($path, 0700, true) && ! is_dir($path))) {
            throw new RuntimeException('Cannot create private environment directory.');
        }
    }

    private static function bytes(string $path): ?string
    {
        clearstatcache(true, $path);
        if (is_link($path) || (file_exists($path) && ! is_file($path))) {
            throw new RuntimeException('Unsafe environment file type.');
        }
        if (! is_file($path)) {
            return null;
        }
        $data = @file_get_contents($path);
        if ($data === false || strlen($data) !== @filesize($path)) {
            throw new RuntimeException('Incomplete environment read.');
        }

        return $data;
    }

    private static function id(string $path): string
    {
        return str_replace('\\', '/', $path);
    }

    public static function observe(string $path): ?string
    {
        $bytes = self::bytes($path);
        if (self::$observed !== null) {
            $id = self::id($path);
            $hash = $bytes === null ? null : hash('sha256', $bytes);
            if (array_key_exists($id, self::$observed) && self::$observed[$id] !== $hash) {
                self::$conflicts[$id] = true;
                throw new RuntimeException('Environment changed externally. Reconcile before retrying.');
            }
            self::$observed[$id] = $hash;
        }

        return $bytes;
    }

    public static function read(string $path): string
    {
        return self::observe($path) ?? throw new RuntimeException('Required environment file missing.');
    }

    public static function forgetDirectory(string $directory): void
    {
        foreach (array_keys(self::$observed ?? []) as $path) {
            if (str_starts_with($path, self::id($directory).'/')) {
                unset(self::$observed[$path]);
            }
        }
    }

    public static function verify(): void
    {
        foreach (array_keys(self::$observed ?? []) as $path) {
            self::observe($path);
        }
    }

    public static function restore(string $path, ?string $bytes): void
    {
        if (isset(self::$conflicts[self::id($path)])) {
            throw new RuntimeException('External changes require manual reconciliation.');
        }
        if (self::observe($path) === $bytes) {
            return;
        }
        if ($bytes !== null) {
            self::write($path, $bytes);
        } elseif (! @unlink($path) || self::bytes($path) !== null) {
            throw new RuntimeException('Could not restore file absence.');
        } elseif (self::$observed !== null) {
            self::$observed[self::id($path)] = null;
        }
    }

    public static function write(string $path, string $bytes): void
    {
        self::observe($path);
        $tmp = dirname($path).DIRECTORY_SEPARATOR.'.env-txn-'.bin2hex(random_bytes(12));
        $stream = @fopen($tmp, 'xb');
        if (! $stream) {
            throw new RuntimeException('Cannot stage environment write.');
        }
        try {
            if (! @chmod($tmp, 0600) || @fwrite($stream, $bytes) !== strlen($bytes) || ! @fflush($stream) || ! @fsync($stream)) {
                throw new RuntimeException('Incomplete environment write.');
            }
            fclose($stream);
            if (self::bytes($tmp) !== $bytes) {
                throw new RuntimeException('Staged environment verification failed.');
            }
            self::observe($path);
            if (! @rename($tmp, $path)) {
                throw new RuntimeException('Environment replacement failed.');
            }
            if (self::$observed !== null) {
                self::$observed[self::id($path)] = hash('sha256', $bytes);
            }
            if (self::read($path) !== $bytes) {
                throw new RuntimeException('Environment verification failed.');
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }
}
