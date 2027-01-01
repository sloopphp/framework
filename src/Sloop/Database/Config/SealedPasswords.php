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
     * Wrap the password of a pool config and of each replica entry.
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
        );
    }

    /**
     * Replace every value under a `password` key, at any depth.
     *
     * At any depth, because a config the validation rejects may hold a replica
     * somewhere else than in the `read` list, and it is kept until it is used.
     *
     * The result is built anew instead of writing into the array: an entry that
     * is a PHP reference would change the config of the caller too.
     *
     * @template TKey of array-key
     * @param  array<TKey, mixed>    $config  Pool config, or an array in it
     * @param  Closure(mixed): mixed $replace Gives the new value of a password
     * @return array<TKey, mixed>
     */
    private static function mapPasswords(#[SensitiveParameter] array $config, Closure $replace): array
    {
        $mapped = [];
        foreach ($config as $key => $value) {
            if ($key === 'password') {
                $mapped[$key] = $replace($value);
            } else {
                $mapped[$key] = \is_array($value) ? self::mapPasswords($value, $replace) : $value;
            }
        }

        return $mapped;
    }
}
