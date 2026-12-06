<?php

declare(strict_types=1);

namespace Sloop\Foundation;

use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Sloop\Error\DomainException;
use Sloop\Http\HttpStatus;

/**
 * Application path management.
 *
 * Manages the base path and provides accessors for standard directory paths.
 * Must be initialized once via init() before use.
 */
final class Path
{
    /**
     * Application root directory path.
     *
     * @var string|null
     */
    private static ?string $basePath = null;

    /**
     * Initialize the base path.
     *
     * @param  string                   $basePath Absolute path to the application root directory
     * @return void
     * @throws InvalidArgumentException If the path is empty or contains a NUL byte
     * @throws RuntimeException         If the path does not exist, or points to something other than a directory
     */
    public static function init(string $basePath): void
    {
        if ($basePath === '') {
            throw new InvalidArgumentException('Base path must not be empty.');
        }

        if (str_contains($basePath, "\0")) {
            throw new InvalidArgumentException('Base path must not contain a NUL byte.');
        }

        $resolved = realpath($basePath);

        if ($resolved === false) {
            throw new RuntimeException(
                'Base path does not exist: ' . $basePath
            );
        }

        if (!is_dir($resolved)) {
            throw new RuntimeException('Base path is not a directory: ' . $basePath);
        }

        self::$basePath = $resolved;
    }

    /**
     * Get the application base path.
     *
     * @param  string          $path Optional relative path to append
     * @return string
     * @throws LogicException  If Path::init() has not been called
     * @throws DomainException If the path contains a NUL byte, or a ".." leaves the directory (400)
     */
    public static function base(string $path = ''): string
    {
        return self::join(self::getBasePath(), $path);
    }

    /**
     * Get the source directory path (src/).
     *
     * @param  string          $path Optional relative path to append
     * @return string
     * @throws LogicException  If Path::init() has not been called
     * @throws DomainException If the path contains a NUL byte, or a ".." leaves the directory (400)
     */
    public static function src(string $path = ''): string
    {
        return self::join(self::base('src'), $path);
    }

    /**
     * Get the configuration directory path (config/).
     *
     * @param  string          $path Optional relative path to append
     * @return string
     * @throws LogicException  If Path::init() has not been called
     * @throws DomainException If the path contains a NUL byte, or a ".." leaves the directory (400)
     */
    public static function config(string $path = ''): string
    {
        return self::join(self::base('config'), $path);
    }

    /**
     * Get the storage directory path (storage/).
     *
     * @param  string          $path Optional relative path to append
     * @return string
     * @throws LogicException  If Path::init() has not been called
     * @throws DomainException If the path contains a NUL byte, or a ".." leaves the directory (400)
     */
    public static function storage(string $path = ''): string
    {
        return self::join(self::base('storage'), $path);
    }

    /**
     * Get the public directory path (public/).
     *
     * @param  string          $path Optional relative path to append
     * @return string
     * @throws LogicException  If Path::init() has not been called
     * @throws DomainException If the path contains a NUL byte, or a ".." leaves the directory (400)
     */
    public static function public(string $path = ''): string
    {
        return self::join(self::base('public'), $path);
    }

    /**
     * Get the routes directory path (routes/).
     *
     * @param  string          $path Optional relative path to append
     * @return string
     * @throws LogicException  If Path::init() has not been called
     * @throws DomainException If the path contains a NUL byte, or a ".." leaves the directory (400)
     */
    public static function routes(string $path = ''): string
    {
        return self::join(self::base('routes'), $path);
    }

    /**
     * Get the tests directory path (tests/).
     *
     * @param  string          $path Optional relative path to append
     * @return string
     * @throws LogicException  If Path::init() has not been called
     * @throws DomainException If the path contains a NUL byte, or a ".." leaves the directory (400)
     */
    public static function tests(string $path = ''): string
    {
        return self::join(self::base('tests'), $path);
    }

    /**
     * Check if the path has been initialized.
     *
     * @return bool
     */
    public static function isInitialized(): bool
    {
        return self::$basePath !== null;
    }

    /**
     * Reset the path state. Intended for testing only.
     *
     * @return void
     */
    public static function reset(): void
    {
        self::$basePath = null;
    }

    /**
     * Get the verified base path.
     *
     * @return string         Resolved base path
     * @throws LogicException If Path::init() has not been called
     */
    private static function getBasePath(): string
    {
        if (self::$basePath === null) {
            throw new LogicException(
                'Path has not been initialized. Call Path::init() first.'
            );
        }

        return self::$basePath;
    }

    /**
     * Join a base path with a relative path, folding "." and ".." without leaving the base.
     *
     * The relative path is folded as a string: "." and empty segments are
     * dropped and ".." removes the segment before it, so a leading separator
     * makes no difference. Symbolic links are not followed, so a link the
     * developer placed under the base stays usable even when it points
     * elsewhere; a link under the base that points outside is not detected.
     * Segments are split at "/", and on Windows at "\" as well, then joined
     * with DIRECTORY_SEPARATOR; a trailing separator is kept. The base path is
     * not part of the message, nor is the relative path, which may come from
     * a visitor.
     *
     * @param  string          $base Base directory path
     * @param  string          $path Relative path to append
     * @return string
     * @throws DomainException If the path contains a NUL byte, or a ".." leaves the base (400)
     */
    private static function join(string $base, string $path): string
    {
        if ($path === '') {
            return $base;
        }
        if (str_contains($path, "\0")) {
            throw new DomainException('The path must not contain a NUL byte.', HttpStatus::BadRequest);
        }

        $normalized = DIRECTORY_SEPARATOR === '\\' ? str_replace('\\', '/', $path) : $path;
        $segments   = [];
        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($segments === []) {
                    throw new DomainException('The path points outside its directory.', HttpStatus::BadRequest);
                }
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }

        $trailing = str_ends_with($normalized, '/') ? DIRECTORY_SEPARATOR : '';
        if ($segments === []) {
            return $base . $trailing;
        }

        return $base . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments) . $trailing;
    }
}
