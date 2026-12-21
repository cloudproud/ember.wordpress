<?php

namespace Cloudproud\EmberWordPress;

use Ember\Pure\Worker;
use RuntimeException;
use Throwable;

/** Only the random connection ID, never a path or credential, comes from WordPress. */
final class Storage
{
    private const DIRECTORY = 0040000;
    private const FILE = 0100000;

    public static function available(): bool
    {
        return self::locate() !== null;
    }

    /** Find a safe parent for setup, or the existing connection even if parent preference changed. */
    private static function locate(?string $id = null): ?string
    {
        if ($id !== null && !preg_match('/\A[a-f0-9]{32}\z/', $id)) {
            return null;
        }
        $root = $_SERVER['DOCUMENT_ROOT'] ?? '';
        if ($root === '' && PHP_SAPI === 'cli' && defined('ABSPATH')) {
            $root = ABSPATH;
        }
        if (!is_string($root) || !str_starts_with($root, '/') || str_contains($root, "\0")
            || !($root = @realpath($root)) || $root === '/' || !@is_dir($root)) {
            return null;
        }
        $explicit = defined('EMBER_PRIVATE_DIR');
        $parents = $explicit ? [EMBER_PRIVATE_DIR] : [dirname($root), getenv('HOME')];
        foreach ($parents as $base) {
            if (!is_string($base) || !str_starts_with($base, '/') || $base === '/' || str_contains($base, "\0")
                || $base === $root || str_starts_with($base, $root . '/')) {
                continue;
            }
            $mode = self::mode($base, self::DIRECTORY);
            if ($mode === null || ($mode & 0022) || ($explicit && $mode !== 0700)
                || @realpath($base) !== $base || !@is_writable($base) || !@is_executable($base)) {
                continue;
            }
            if ($id === null) {
                return $base;
            }
            $dir = $base . '/.ember-' . $id;
            if (self::mode($dir, self::DIRECTORY) === 0700) {
                return $dir;
            }
        }
        return null;
    }

    /** Never follow links or accept a shared credential inode. */
    private static function mode(string $path, int $type): ?int
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if (!$stat || ($stat['mode'] & 0170000) !== $type || ($type === self::FILE && $stat['nlink'] !== 1)
            || (function_exists('posix_geteuid') && $stat['uid'] !== posix_geteuid())) {
            return null;
        }
        return $stat['mode'] & 0777;
    }

    public static function create(#[\SensitiveParameter] string $key, string $service): string
    {
        set_error_handler(static fn() => true);
        try {
            $mask = umask(0077);
            $base = self::locate();
            $id = bin2hex(random_bytes(16));
            $path = $base . '/.ember-' . $id;
            if ($base === null || !mkdir($path, 0700)) {
                throw new RuntimeException();
            }
            // Only roll back a directory that this call created exclusively.
            $dir = $path;
            $queue = $dir . '/queue';
            $keyFile = $dir . '/connection.key';
            if (!mkdir($queue, 0700) || !($file = fopen($keyFile, 'xb'))) {
                throw new RuntimeException();
            }
            try {
                if (self::mode($keyFile, self::FILE) !== 0600 || fwrite($file, $key) !== strlen($key) || !fflush($file)) {
                    throw new RuntimeException();
                }
            } finally {
                fclose($file);
            }
            (new Worker($queue, $keyFile, $service))->prepare();
            return $id;
        } catch (Throwable) {
            if (isset($dir)) {
                self::cleanup($dir);
            }
            throw new RuntimeException('Cannot prepare private Ember storage.');
        } finally {
            if (isset($mask)) {
                umask($mask);
            }
            restore_error_handler();
        }
    }

    /** The capture path does not even stat the credential. */
    public static function queue(string $id): string
    {
        $dir = self::locate($id);
        if ($dir === null || self::mode($dir . '/queue', self::DIRECTORY) !== 0700) {
            throw new RuntimeException('Private Ember queue unavailable.');
        }
        return $dir . '/queue';
    }

    public static function keyFile(string $id): string
    {
        $dir = self::locate($id);
        if ($dir === null || self::mode($dir . '/connection.key', self::FILE) !== 0600) {
            throw new RuntimeException('Private Ember credential unavailable.');
        }
        return $dir . '/connection.key';
    }

    public static function remove(string $id): bool
    {
        $dir = self::locate($id);
        return $dir !== null && self::cleanup($dir);
    }

    /** Only remove known SDK files; unexpected entries prevent rmdir and signal incomplete cleanup. */
    private static function cleanup(string $dir): bool
    {
        $keyFile = $dir . '/connection.key';
        if (self::mode($keyFile, self::FILE) !== null) {
            @unlink($keyFile);
        }
        $queue = $dir . '/queue';
        if (self::mode($queue, self::DIRECTORY) === 0700) {
            foreach (@scandir($queue, SCANDIR_SORT_NONE) ?: [] as $name) {
                $slot = preg_match('/\A(?:0|[1-9][0-9]{0,2})\z/', $name) && (int) $name < 256;
                if (($slot || in_array($name, ['public', 'identity', 'worker'], true))
                    && self::mode($queue . '/' . $name, self::FILE) !== null) {
                    @unlink($queue . '/' . $name);
                }
            }
            @rmdir($queue);
        }
        return @rmdir($dir);
    }
}
