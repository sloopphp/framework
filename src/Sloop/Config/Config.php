<?php

declare(strict_types=1);

namespace Sloop\Config;

use LogicException;
use RuntimeException;
use Sloop\Support\Arr;

/**
 * Application configuration management.
 *
 * Loads PHP array files from a config directory, merges environment-specific
 * overrides, and provides dot-notation access. Immutable after loading.
 */
final class Config
{
    /**
     * Singleton instance for static access.
     *
     * @var self|null
     */
    private static ?self $instance = null;

    /**
     * All loaded configuration values.
     *
     * @var array<array-key, mixed>
     */
    private array $items = [];

    /**
     * Whether the configuration has been loaded and frozen.
     *
     * @var bool
     */
    private bool $frozen = false;

    /**
     * Load configuration files from the given directory.
     *
     * Reads all PHP files in the base config directory, then merges
     * environment-specific overrides from the subdirectory matching
     * the given environment name. A file name with dots is nested under the
     * keys it names (app.mail.php is read as 'app.mail'), and its values are
     * merged with what other files of the same directory write under those
     * keys. An array with only integer keys in an
     * override replaces a base array that also has only integer keys (or a
     * missing or non-array value) instead of being appended to it. An array
     * whose shape differs from the base array's (integer keys only against
     * string keys, or the reverse) is rejected.
     *
     * @param  string                 $configPath  Absolute path to the config directory
     * @param  string|null            $environment Environment name (e.g. 'production', 'testing')
     * @return void
     * @throws InvalidConfigException If the config directory does not exist, a config file does not return an array, a config file name has a segment that is empty, only digits or an integer key, two files of the same directory write the same key, a list and an array with string keys meet under one key in two files, a file name puts keys under a value that is not an array with string keys, the environment name contains characters outside [A-Za-z0-9_-], or an environment override differs in shape from the base
     * @throws LogicException         If already loaded
     * @throws RuntimeException       If the config directory cannot be scanned
     */
    public static function load(string $configPath, ?string $environment = null): void
    {
        $instance = self::getInstance();

        // The environment name becomes a path segment under the config
        // directory whose PHP files get executed; reject anything that could
        // escape it (e.g. an APP_ENV of '../../evil' from a tainted process env).
        if ($environment !== null && preg_match('/\A[A-Za-z0-9_-]+\z/', $environment) !== 1) {
            throw new InvalidConfigException(
                'Invalid environment name: ' . $environment
                . ' (only [A-Za-z0-9_-] is allowed)'
            );
        }

        if ($instance->frozen) {
            throw new LogicException('Configuration has already been loaded.');
        }

        if (!is_dir($configPath)) {
            throw new InvalidConfigException(
                'Config directory does not exist: ' . $configPath
            );
        }

        $instance->items = self::loadDirectory($configPath);

        if ($environment !== null) {
            $envPath = $configPath . \DIRECTORY_SEPARATOR . $environment;

            if (is_dir($envPath)) {
                $envItems        = self::loadDirectory($envPath);
                $instance->items = self::mergeOverride($instance->items, $envItems, $environment);
            }
        }

        $instance->frozen = true;
    }

    /**
     * Get a configuration value using dot notation.
     *
     * Returns `mixed` because a config file may hold any value at any depth.
     * Prefer getString() / getInt() / getFloat() / getBool() so that the
     * calling code receives a concrete type instead of propagating `mixed`
     * into the application layer.
     *
     * Reading under a value that is neither an array nor null
     * ('database.url.port' where 'database.url' is a string) throws, because
     * the config holds something other than what the key expects; a null on
     * the way counts as a missing key. The message names that value's key
     * and type, not the rest of the key, which may come from a request.
     *
     * @param  string                 $key     Dot-notated configuration key (e.g. 'database.host')
     * @param  mixed                  $default Value to return if the key does not exist
     * @return mixed
     * @throws InvalidConfigException If a segment before the last one holds a value that is neither an array nor null
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        $value    = self::getInstance()->items;
        $segments = explode('.', $key);
        foreach ($segments as $depth => $segment) {
            if ($value === null) {
                return $default;
            }
            if (!\is_array($value)) {
                throw new InvalidConfigException(
                    'Config ' . implode('.', \array_slice($segments, 0, $depth))
                    . ' must be an array to read a key under it, ' . get_debug_type($value) . ' given.'
                );
            }
            if (!\array_key_exists($segment, $value)) {
                return $default;
            }

            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * Get a string configuration value using dot notation.
     *
     * Returns the default if the key is missing or its value is null.
     * Strict: only actual string values are accepted (no implicit casting);
     * a value of another type is a mistake in the config file and throws.
     *
     * @param  string                 $key     Dot-notated configuration key
     * @param  string                 $default Value to return if the key is missing or its value is null
     * @return string
     * @throws InvalidConfigException If the value is neither null nor a string, or a segment before the last one holds a value that is neither an array nor null
     */
    public static function getString(string $key, string $default = ''): string
    {
        $value = self::get($key);
        if ($value === null) {
            return $default;
        }
        if (!\is_string($value)) {
            throw self::wrongType($key, 'a string', $value);
        }

        return $value;
    }

    /**
     * Get an int configuration value using dot notation.
     *
     * Returns the default if the key is missing or its value is null.
     * Strict: numeric strings such as '3306' are not accepted, so a port
     * written as a quoted string in a config file throws rather than being
     * silently converted or replaced by the default.
     *
     * @param  string                 $key     Dot-notated configuration key
     * @param  int                    $default Value to return if the key is missing or its value is null
     * @return int
     * @throws InvalidConfigException If the value is neither null nor an int, or a segment before the last one holds a value that is neither an array nor null
     */
    public static function getInt(string $key, int $default = 0): int
    {
        $value = self::get($key);
        if ($value === null) {
            return $default;
        }
        if (!\is_int($value)) {
            throw self::wrongType($key, 'an int', $value);
        }

        return $value;
    }

    /**
     * Get a float configuration value using dot notation.
     *
     * Returns the default if the key is missing or its value is null. Int
     * values are promoted to float to match PHP's native type promotion
     * behavior; a value of any other type throws.
     *
     * @param  string                 $key     Dot-notated configuration key
     * @param  float                  $default Value to return if the key is missing or its value is null
     * @return float
     * @throws InvalidConfigException If the value is neither null, a float nor an int, or a segment before the last one holds a value that is neither an array nor null
     */
    public static function getFloat(string $key, float $default = 0.0): float
    {
        $value = self::get($key);
        if ($value === null) {
            return $default;
        }
        if (!\is_float($value) && !\is_int($value)) {
            throw self::wrongType($key, 'a float or an int', $value);
        }

        return (float) $value;
    }

    /**
     * Get a bool configuration value using dot notation.
     *
     * Returns the default if the key is missing or its value is null.
     * Strict: truthy values such as 1 or 'true' are not accepted and throw.
     * Values that come from environment variables should be normalized by
     * Env before being placed into a config file.
     *
     * @param  string                 $key     Dot-notated configuration key
     * @param  bool                   $default Value to return if the key is missing or its value is null
     * @return bool
     * @throws InvalidConfigException If the value is neither null nor a bool, or a segment before the last one holds a value that is neither an array nor null
     */
    public static function getBool(string $key, bool $default = false): bool
    {
        $value = self::get($key);
        if ($value === null) {
            return $default;
        }
        if (!\is_bool($value)) {
            throw self::wrongType($key, 'a bool', $value);
        }

        return $value;
    }

    /**
     * Build the exception for a value of the wrong type.
     *
     * The message names the key and the types, not the value, which may be
     * a secret such as a password. The attribute keeps it out of the trace.
     *
     * @param  string                 $key      Dot-notated configuration key
     * @param  string                 $expected Description of the expected type, with its article
     * @param  mixed                  $value    Value found under the key
     * @return InvalidConfigException
     */
    private static function wrongType(string $key, string $expected, #[\SensitiveParameter] mixed $value): InvalidConfigException
    {
        return new InvalidConfigException(
            'Config ' . $key . ' must be ' . $expected . ', ' . get_debug_type($value) . ' given.'
        );
    }

    /**
     * Check if a configuration key exists.
     *
     * Returns false, without throwing, when a segment before the last one
     * holds a value that is not an array (get() returns the default for a
     * null there and throws for anything else), so a key built from a
     * request can be checked before it is read.
     *
     * @param  string $key Dot-notated configuration key
     * @return bool
     */
    public static function has(string $key): bool
    {
        return Arr::has(self::getInstance()->items, $key);
    }

    /**
     * Get all configuration values.
     *
     * @return array<array-key, mixed>
     */
    public static function all(): array
    {
        return self::getInstance()->items;
    }

    /**
     * Execute a callback with temporary configuration overrides.
     *
     * Overrides bypass the frozen state for the duration of the callback.
     * Original configuration is restored after execution.
     *
     * @template T
     * @param  array<string, mixed> $overrides Key-value pairs to override (dot notation supported)
     * @param  callable(): T        $callback  Code to execute with overrides
     * @return T
     */
    public static function withConfig(#[\SensitiveParameter] array $overrides, callable $callback): mixed
    {
        $instance = self::getInstance();
        $original = $instance->items;

        try {
            foreach ($overrides as $key => $value) {
                $instance->items = Arr::set($instance->items, $key, $value);
            }

            return $callback();
        } finally {
            $instance->items = $original;
        }
    }

    /**
     * Check if the configuration has been loaded.
     *
     * @return bool
     */
    public static function isLoaded(): bool
    {
        return self::getInstance()->frozen;
    }

    /**
     * Reset all configuration state. Intended for testing only.
     *
     * @return void
     */
    public static function reset(): void
    {
        self::$instance = null;
    }

    /**
     * Get the singleton instance.
     *
     * @return self
     */
    private static function getInstance(): self
    {
        self::$instance ??= new self();

        return self::$instance;
    }

    /**
     * Merge environment overrides into the base configuration.
     *
     * Arrays with string keys merge recursively. An array whose keys are all
     * integers (a list, a list with gaps such as array_filter() leaves, or a
     * map of PDO attributes) replaces such an array, or a missing or
     * non-array value, as a whole and keeps its keys, so the base entries do
     * not stay. An array over an array of the other shape (integer keys only
     * over one with a string key, the empty array included, or the reverse)
     * would mix the two, so it is rejected; an empty base array takes either
     * shape. Integer keys inside an array with string keys are appended.
     *
     * @param  array<array-key, mixed> $base        Base configuration
     * @param  array<array-key, mixed> $override    Environment overrides
     * @param  string                  $environment Environment name, for the exception message
     * @param  string                  $prefix      Dot-notated key of $base, empty at the top
     * @return array<array-key, mixed>
     * @throws InvalidConfigException  If an override array and the array it falls on differ in shape
     */
    private static function mergeOverride(#[\SensitiveParameter] array $base, #[\SensitiveParameter] array $override, string $environment, string $prefix = ''): array
    {
        foreach ($override as $key => $value) {
            $current = $base[$key] ?? null;

            if (\is_int($key)) {
                $base[] = $value;
            } elseif (!\is_array($value) || !\is_array($current) || $current === []) {
                $base[$key] = $value;
            } elseif (self::hasOnlyIntKeys($value) !== self::hasOnlyIntKeys($current)) {
                throw new InvalidConfigException(
                    'Config "' . $prefix . $key . '" in environment "' . $environment . '" is '
                    . (self::hasOnlyIntKeys($value) ? 'a list' : 'an array with string keys')
                    . ' but the base value is ' . (self::hasOnlyIntKeys($current) ? 'a list' : 'an array with string keys')
                    . '; write the same shape as the base.',
                );
            } elseif (self::hasOnlyIntKeys($value)) {
                $base[$key] = $value;
            } else {
                $base[$key] = self::mergeOverride($current, $value, $environment, $prefix . $key . '.');
            }
        }

        return $base;
    }

    /**
     * Check whether every key of the array is an integer (true for an empty array).
     *
     * @param  array<array-key, mixed> $array Array to check
     * @return bool
     */
    private static function hasOnlyIntKeys(array $array): bool
    {
        foreach (array_keys($array) as $key) {
            if (!\is_int($key)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Load all PHP files from a directory as configuration arrays.
     *
     * Each file is expected to return an array. The filename (without extension)
     * names the key it is read under; dots in it nest the key, so app.mail.php
     * is read as 'app.mail'. Files are read with fewer dots first, so a file
     * that nests under another is merged after it whatever order glob()
     * returns them in.
     *
     * @param  string                  $directory Absolute path to the directory
     * @return array<array-key, mixed>
     * @throws RuntimeException        If the directory cannot be scanned
     * @throws InvalidConfigException  If a config file does not return an array, a file name has a segment that is empty, only digits or an integer key, two files write the same key, a list and an array with string keys meet under one key, or a file name puts keys under a value that is not an array with string keys
     */
    private static function loadDirectory(string $directory): array
    {
        $items = [];
        $files = glob($directory . \DIRECTORY_SEPARATOR . '*.php');

        if ($files === false) {
            throw new RuntimeException(
                'Failed to scan config directory: ' . $directory
            );
        }

        $byKey = [];
        foreach ($files as $file) {
            $segments = explode('.', basename($file, '.php'));
            foreach ($segments as $segment) {
                // An empty segment would only be readable with a key such as
                // 'mail.'. A segment of only digits, or one PHP turns into an
                // integer key ('-1'), would make the array a list to
                // environment overrides.
                if (preg_match('/\A\d*\z/', $segment) === 1 || (string) (int) $segment === $segment) {
                    throw new InvalidConfigException(
                        'Config file name must be dot-separated names that are not empty, only digits or an integer: ' . $file
                    );
                }
            }
            $byKey[] = [$segments, $file];
        }
        // Only the number of segments decides the order. Names with the same
        // number of segments never write under each other's keys, so their
        // order does not change the result. Which file an error names can
        // depend on it; that order is glob()'s sorted one, which usort() keeps
        // because it is stable.
        usort($byKey, static fn (array $a, array $b): int => \count($a[0]) <=> \count($b[0]));

        foreach ($byKey as [$segments, $file]) {
            $value = require $file;

            if (!\is_array($value)) {
                throw new InvalidConfigException(
                    'Config file must return an array, got ' . get_debug_type($value) . ': ' . $file
                );
            }

            $items = self::mergeFile($items, $segments[0], \array_slice($segments, 1), $value, $file, '');
        }

        return $items;
    }

    /**
     * Put the values of one config file under the keys its file name names.
     *
     * A key on the way that is missing or null becomes an array. One that
     * holds a value other than an array with string keys (a scalar, or a list,
     * which is one value as in environment overrides) cannot take keys under
     * it and is rejected. Where other files of the directory already wrote
     * under the same key, the values are merged (see mergeFileValue()).
     *
     * @param  array<array-key, mixed> $items   Values read so far
     * @param  string                  $segment Key of $items the file name names next
     * @param  list<string>            $rest    Keys the file name names under $segment, outermost first
     * @param  array<array-key, mixed> $value   Values the file returned
     * @param  string                  $file    Path of the file, for the exception message
     * @param  string                  $prefix  Dot-notated key of $items, empty at the top
     * @return array<array-key, mixed>
     * @throws InvalidConfigException  If a key on the way is not an array with string keys, the file writes a key another file already wrote, or a list and an array with string keys meet under one key
     */
    private static function mergeFile(#[\SensitiveParameter] array $items, string $segment, array $rest, #[\SensitiveParameter] array $value, string $file, string $prefix): array
    {
        $key     = $prefix . $segment;
        $current = $items[$segment] ?? null;

        // A file that returns an empty array leaves what other files of the
        // directory wrote under its key, even a scalar; it writes [] only where
        // nothing is.
        if ($rest === [] && $value === []) {
            $items[$segment] = $current ?? [];

            return $items;
        }

        if ($current !== null && !\is_array($current)) {
            throw new InvalidConfigException(
                'Config ' . $key . ' is not an array, so ' . $file . ' cannot add keys under it.'
            );
        }

        if ($rest === []) {
            $items[$segment] = self::mergeFileValue($current, $value, $key, $file);

            return $items;
        }

        if ($current !== null && $current !== [] && self::hasOnlyIntKeys($current)) {
            throw new InvalidConfigException(
                'Config ' . $key . ' is a list, so ' . $file . ' cannot add keys under it.'
            );
        }

        $items[$segment] = self::mergeFile($current ?? [], $rest[0], \array_slice($rest, 1), $value, $file, $key . '.');

        return $items;
    }

    /**
     * Merge a value of a config file into what other files wrote under the same key.
     *
     * A null on either side counts as not written, and an empty array takes
     * the other side's value. Arrays with string keys on both sides merge key
     * by key. A list is one value, as in environment overrides, so two lists
     * under one key are the same key written twice, and a list against an
     * array with string keys is a mismatch of shape. Any other key both sides
     * write is rejected, since neither file is the base of the other.
     *
     * @param  mixed                  $current Value other files wrote under the key
     * @param  mixed                  $value   Value of the file
     * @param  string                 $key     Dot-notated key, for the exception message
     * @param  string                 $file    Path of the file, for the exception message
     * @return mixed
     * @throws InvalidConfigException If both sides write the key, unless both are arrays with string keys (or one side is null or an empty array)
     */
    private static function mergeFileValue(#[\SensitiveParameter] mixed $current, #[\SensitiveParameter] mixed $value, string $key, string $file): mixed
    {
        if ($current === null || $current === []) {
            return $value ?? $current;
        }
        if ($value === null || $value === []) {
            return $current;
        }
        if (!\is_array($current) || !\is_array($value)) {
            throw new InvalidConfigException(
                'Config ' . $key . ' is written in two files; ' . $file . ' writes it again.'
            );
        }
        if (self::hasOnlyIntKeys($current) !== self::hasOnlyIntKeys($value)) {
            throw new InvalidConfigException(
                'Config ' . $key . ' is a list in one file and an array with string keys in another; ' . $file . ' writes the other shape.'
            );
        }
        if (self::hasOnlyIntKeys($current)) {
            throw new InvalidConfigException(
                'Config ' . $key . ' is written in two files; ' . $file . ' writes it again.'
            );
        }

        foreach ($value as $name => $item) {
            $current[$name] = self::mergeFileValue($current[$name] ?? null, $item, $key . '.' . $name, $file);
        }

        return $current;
    }
}
