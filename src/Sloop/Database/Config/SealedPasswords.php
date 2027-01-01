<?php

declare(strict_types=1);

namespace Sloop\Database\Config;

use Closure;
use SensitiveParameter;
use SensitiveParameterValue;

/**
 * Wraps the passwords of a raw pool config, so that a dump of what keeps the config does not show them.
 *
 * Only the passwords are wrapped. The rest, such as the host, is what a dump
 * is read for.
 *
 * @internal
 */
final class SealedPasswords
{
    /**
     * How many arrays down a `password` key is looked for: `read`, and a replica entry in it.
     *
     * Limited, because an array can hold a reference to itself.
     *
     * @var int
     */
    private const int DEPTH = 2;

    /**
     * Wrap the values under a `password` key, in the pool config and in the arrays as deep as a replica entry.
     *
     * A null password stays null, so a dump tells a missing password from a
     * hidden one.
     *
     * @param  array<string, mixed> $config Raw pool config
     * @return array<string, mixed>
     */
    public static function seal(#[SensitiveParameter] array $config): array
    {
        return self::mapPasswords(
            $config,
            static fn (#[SensitiveParameter] mixed $password): ?SensitiveParameterValue => $password === null ? null : new SensitiveParameterValue($password),
            self::DEPTH,
        );
    }

    /**
     * Undo seal().
     *
     * @param  array<string, mixed> $config Pool config from seal()
     * @return array<string, mixed>
     */
    public static function unseal(array $config): array
    {
        return self::mapPasswords(
            $config,
            static fn (mixed $password): mixed => $password instanceof SensitiveParameterValue ? $password->getValue() : $password,
            self::DEPTH,
        );
    }

    /**
     * Replace every value under a `password` key, in the array and in the arrays down to the depth.
     *
     * Not only in the `read` list, because a config the validation rejects may
     * hold a replica somewhere else, and it is kept until it is used.
     *
     * The result is built anew instead of writing into the array: an entry that
     * is a PHP reference would change the config of the caller too.
     *
     * @template TKey of array-key
     * @param  array<TKey, mixed>    $config  Pool config, or an array in it
     * @param  Closure(mixed): mixed $replace Gives the new value of a password
     * @param  int                   $depth   How many arrays further down to look
     * @return array<TKey, mixed>
     */
    private static function mapPasswords(#[SensitiveParameter] array $config, Closure $replace, int $depth): array
    {
        $mapped = [];
        foreach ($config as $key => $value) {
            if ($key === 'password') {
                $mapped[$key] = $replace($value);
            } else {
                $mapped[$key] = $depth > 0 && \is_array($value) ? self::mapPasswords($value, $replace, $depth - 1) : $value;
            }
        }

        return $mapped;
    }
}
