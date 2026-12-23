<?php

declare(strict_types=1);

namespace Specrig\Behat;

/**
 * A service run with other text in place of a file of it, as "What a suite does under a
 * break" in the protocol's cells.md has it: what PHP includes comes through this wrapper.
 */
final class Broken
{
    // STREAM_OPEN_FOR_INCLUDE, which PHP gives a wrapper and keeps no name for.
    private const INCLUDED = 128;

    /** @var array<string, string> */
    private static array $replace = [];
    private static string $taken = '';

    /** @var resource|null */
    public $context;

    /** @var resource|false */
    private $handle = false;

    public static function directory(): ?string
    {
        return (string) getenv('SPECRIG_BREAK') ?: null;
    }

    public static function install(): void
    {
        $at = self::directory();
        if ($at === null || self::$taken !== '') {
            return;
        }
        self::$taken = "{$at}/taken";
        $overlay = json_decode((string) file_get_contents("{$at}/overlay.json"), true, flags: JSON_THROW_ON_ERROR);
        foreach ($overlay['Replace'] as $file => $text) {
            self::$replace[realpath($file) ?: $file] = $text;
        }
        if (self::$replace === []) {
            touch(self::$taken);
            return;
        }
        self::wrap();
    }

    private static function wrap(): void
    {
        stream_wrapper_unregister('file');
        stream_wrapper_register('file', self::class);
    }

    private static function plainly(callable $do): mixed
    {
        stream_wrapper_restore('file');
        try {
            return $do();
        } finally {
            self::wrap();
        }
    }

    private static function instead(string $path): ?string
    {
        $text = self::$replace[realpath($path) ?: $path] ?? null;
        if ($text === null) {
            return null;
        }
        try {
            token_get_all((string) file_get_contents($text), TOKEN_PARSE);
            touch(self::$taken);
        } catch (\ParseError) {
            // Not taken: the include that follows fails on it.
        }
        return $text;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        $this->handle = self::plainly(function () use ($path, $mode, $options) {
            $file = $options & self::INCLUDED ? self::instead($path) ?? $path : $path;
            $found = (bool) ($options & STREAM_USE_PATH);
            return $this->context === null ? fopen($file, $mode, $found) : fopen($file, $mode, $found, $this->context);
        });
        return $this->handle !== false;
    }

    public function stream_read(int $count): string|false
    {
        return fread($this->handle, $count);
    }

    public function stream_write(string $data): int
    {
        return (int) fwrite($this->handle, $data);
    }

    public function stream_eof(): bool
    {
        return feof($this->handle);
    }

    public function stream_tell(): int
    {
        return (int) ftell($this->handle);
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        return fseek($this->handle, $offset, $whence) === 0;
    }

    public function stream_flush(): bool
    {
        return fflush($this->handle);
    }

    public function stream_close(): void
    {
        fclose($this->handle);
    }

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return fstat($this->handle);
    }

    public function stream_lock(int $operation): bool
    {
        return $operation === 0 || flock($this->handle, $operation);
    }

    public function stream_truncate(int $size): bool
    {
        return ftruncate($this->handle, max(0, $size));
    }

    public function stream_set_option(int $option, int $first, ?int $second): bool
    {
        return false;
    }

    /** @return resource|false */
    public function stream_cast(int $as)
    {
        return $this->handle;
    }

    public function stream_metadata(string $path, int $option, mixed $value): bool
    {
        return self::plainly(fn (): bool => match ($option) {
            STREAM_META_TOUCH => touch($path, ...$value),
            STREAM_META_OWNER, STREAM_META_OWNER_NAME => chown($path, $value),
            STREAM_META_GROUP, STREAM_META_GROUP_NAME => chgrp($path, $value),
            STREAM_META_ACCESS => chmod($path, $value),
            default => false,
        });
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        $stat = $flags & STREAM_URL_STAT_LINK ? lstat(...) : stat(...);
        return self::plainly(fn () => $flags & STREAM_URL_STAT_QUIET ? @$stat($path) : $stat($path));
    }

    public function unlink(string $path): bool
    {
        return self::plainly(fn (): bool => unlink($path));
    }

    public function rename(string $from, string $to): bool
    {
        return self::plainly(fn (): bool => rename($from, $to));
    }

    public function mkdir(string $path, int $mode, int $options): bool
    {
        return self::plainly(fn (): bool => mkdir($path, $mode, (bool) ($options & STREAM_MKDIR_RECURSIVE)));
    }

    public function rmdir(string $path, int $options): bool
    {
        return self::plainly(fn (): bool => rmdir($path));
    }

    public function dir_opendir(string $path, int $options): bool
    {
        $this->handle = self::plainly(fn () => opendir($path));
        return $this->handle !== false;
    }

    public function dir_readdir(): string|false
    {
        return readdir($this->handle);
    }

    public function dir_rewinddir(): bool
    {
        rewinddir($this->handle);
        return true;
    }

    public function dir_closedir(): bool
    {
        closedir($this->handle);
        return true;
    }
}
