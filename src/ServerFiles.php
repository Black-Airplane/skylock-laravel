<?php

namespace BlackAirplane\SkyLockReporter;

/**
 * The one class that reads the server's files, so what the reporter can
 * read of a server is in one place to review. It reads plain files and asks
 * when they changed; it never runs a command, and nothing it reads leaves
 * the server from here. What does leave is decided by its callers, which
 * send names from fixed lists, versions, counts and yes or no.
 *
 * Whatever it can't read (a missing file, permissions, open_basedir) is
 * null or false: "couldn't measure", never a failure.
 */
final class ServerFiles
{
    /** The filesystem root it reads from; tests point it somewhere else. */
    public static string $root = '';

    /**
     * Tests say when a file was put where it is, by its path on disk: a
     * file's status time can't be set, only waited for.
     *
     * @var array<string, int>
     */
    public static array $placed = [];

    /**
     * Lists in the format dpkg and apt share are read this much at a time,
     * whole entries only, so none of them is ever in memory at once:
     * Ubuntu's security lists run to tens of megabytes late in a release's life.
     */
    private const LIST_CHUNK_BYTES = 4 * 1024 * 1024;

    /** A list bigger than this isn't one apt wrote. */
    private const LIST_MAX_BYTES = 256 * 1024 * 1024;

    /**
     * Where a path on the server is, under the root.
     */
    public static function path(string $path): string
    {
        return self::$root.$path;
    }

    /**
     * A file on the server, or as much of it as $bytes.
     *
     * @param  int<1, max>  $bytes  the most it reads of the file
     */
    public static function read(string $path, int $bytes = 65536): ?string
    {
        return self::readPath(self::$root.$path, $bytes);
    }

    /**
     * A file at a path as given: one of the app's own, or one found by matching().
     *
     * @param  int<1, max>  $bytes  the most it reads of the file
     */
    public static function readPath(string $path, int $bytes = 65536): ?string
    {
        // open_basedir and permissions can say no: that's "couldn't measure", never a failure.
        $contents = @is_file($path) && @is_readable($path) ? @file_get_contents($path, length: $bytes) : false;

        return $contents === false ? null : $contents;
    }

    public static function exists(string $path): bool
    {
        return @file_exists(self::$root.$path);
    }

    public static function isDirectory(string $path): bool
    {
        return @is_dir(self::$root.$path);
    }

    /**
     * When a file on the server was last written, or null when it isn't there to see.
     */
    public static function changedAt(string $file): ?int
    {
        $path = self::$root.$file;
        // PHP remembers what it last saw of a file for the life of the process: ask the disk.
        clearstatcache(true, $path);
        $changed = @is_file($path) ? @filemtime($path) : false;

        return $changed === false ? null : $changed;
    }

    /**
     * When a file was put where it is (its status last changed), which an
     * upgrade sets to when it ran. Its written time is the date inside the
     * package instead. Null when it isn't there to see.
     */
    public static function placedAt(string $file): ?int
    {
        return self::placedAtPath(self::$root.$file);
    }

    /**
     * The same for a file at a path as given: one found by matching().
     */
    public static function placedAtPath(string $path): ?int
    {
        clearstatcache(true, $path);
        $placed = @is_file($path) ? (self::$placed[$path] ?? @filectime($path)) : false;

        return $placed === false ? null : $placed;
    }

    /**
     * When a file at a path as given (one of the app's own) was last written.
     */
    public static function changedAtPath(string $path): ?int
    {
        clearstatcache(true, $path);
        $changed = @is_file($path) ? @filemtime($path) : false;

        return $changed === false ? null : $changed;
    }

    /**
     * Where a link at a path as given points, as it's written: the folder a
     * process runs in (/proc/<id>/cwd, which the kernel shows only to the
     * process's own user). Null when it isn't a link, or can't be read.
     */
    public static function linkTarget(string $path): ?string
    {
        $target = @is_link($path) ? @readlink($path) : false;

        return $target === false ? null : $target;
    }

    /**
     * When a link at a path as given was last pointed somewhere: for the
     * link a deploy moves to its new folder, when that deploy went live.
     */
    public static function linkChangedAt(string $path): ?int
    {
        clearstatcache(true, $path);
        $link = @is_link($path) ? @lstat($path) : false;

        return is_array($link) ? $link['mtime'] : null;
    }

    /**
     * Whether every account on the server can read a file at a path as
     * given, by its mode. Null when it isn't there to see.
     */
    public static function readableByAll(string $path): ?bool
    {
        clearstatcache(true, $path);
        $mode = @is_file($path) ? @fileperms($path) : false;

        return $mode === false ? null : ($mode & 0004) === 0004;
    }

    /**
     * The paths on the server matching a pattern, as they are on disk (the
     * root included). Null when it couldn't look.
     *
     * @return list<string>|null
     */
    public static function matching(string $pattern): ?array
    {
        $paths = @glob(self::$root.$pattern);

        return is_array($paths) ? $paths : null;
    }

    /**
     * The names at the top of a folder at a path as given (one of the
     * app's own), without `.` and `..`. Null when it couldn't look.
     *
     * @return list<string>|null
     */
    public static function namesIn(string $folder): ?array
    {
        $names = @is_dir($folder) ? @scandir($folder) : false;

        return is_array($names) ? array_values(array_diff($names, ['.', '..'])) : null;
    }

    /**
     * Calls $each with every entry of a list in the format dpkg and apt
     * share (a field a line, an empty line between entries) that names a
     * package, its architecture and its version, with those fields, its
     * status and the source package it was built from when the entry says.
     * It reads a few megabytes at a time, whole entries only.
     *
     * False when it couldn't read the whole file, or the file changed while
     * it read (apt writes a new list beside the old and moves it into
     * place): a count from part of a list could leave a package out.
     *
     * @param  callable(array{Package: string, Architecture: string, Version: string, Status?: string, Source?: string}): void  $each
     */
    public static function eachEntry(string $path, callable $each): bool
    {
        $file = fn (): array => [@fileinode($path), @filesize($path), @filemtime($path)];
        clearstatcache(true, $path);
        if (! @is_file($path) || ! @is_readable($path)) {
            return false;
        }
        $before = $file();
        $size = $before[1];
        if (in_array(false, $before, true) || ! is_int($size) || $size > self::LIST_MAX_BYTES) {
            return false;
        }

        $rest = '';
        for ($offset = 0; $offset < $size; $offset += self::LIST_CHUNK_BYTES) {
            $chunk = @file_get_contents($path, offset: $offset, length: self::LIST_CHUNK_BYTES);
            if ($chunk === false || $chunk === '') {
                return false;
            }

            $text = $rest.$chunk;
            $end = $offset + self::LIST_CHUNK_BYTES >= $size ? strlen($text) : strrpos($text, "\n\n");
            if ($end === false) {
                $rest = $text;

                continue;
            }

            self::entries(substr($text, 0, $end), $each);
            $rest = substr($text, $end + 2);
        }

        clearstatcache(true, $path);

        return $file() === $before;
    }

    /**
     * @param  callable(array{Package: string, Architecture: string, Version: string, Status?: string, Source?: string}): void  $each
     */
    private static function entries(string $text, callable $each): void
    {
        preg_match_all('/^(Package|Architecture|Version|Status|Source): *(\S.*?) *$/m', $text, $fields, PREG_SET_ORDER);

        /** @var array<string, string> $entry */
        $entry = [];
        $done = function () use (&$entry, $each): void {
            if (isset($entry['Package'], $entry['Architecture'], $entry['Version'])) {
                $each($entry);
            }
            $entry = [];
        };

        foreach ($fields as [, $field, $value]) {
            // Every entry starts with its package's name.
            if ($field === 'Package') {
                $done();
            }
            $entry[$field] = $value;
        }
        $done();
    }
}
