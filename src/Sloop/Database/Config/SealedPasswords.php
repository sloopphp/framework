<?php

declare(strict_types=1);

namespace Sloop\Database\Config;

use Closure;
use ReflectionReference;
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
     * Wrap every value under a `password` key, at any depth.
     *
     * A null password stays null, so a dump tells a missing password from a
     * hidden one.
     *
     * A config that is not an array is returned as it is: it fails when its
     * connection is used, and one that is not used must not stop the others.
     *
     * @param  mixed                                                            $config Raw pool config
     * @return ($config is array<string, mixed> ? array<string, mixed> : mixed)
     */
    public static function seal(#[SensitiveParameter] mixed $config): mixed
    {
        return !\is_array($config) ? $config : self::mapPasswords(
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
     * is a PHP reference would change the config of the caller too. An array
     * that holds itself, which takes a reference, becomes empty where it comes
     * up again.
     *
     * @template TKey of array-key
     * @param  array<TKey, mixed>    $config  Pool config, or an array in it
     * @param  Closure(mixed): mixed $replace Gives the new value of a password
     * @param  list<string>          $within  IDs of the references this array was reached through
     * @return array<TKey, mixed>
     */
    private static function mapPasswords(#[SensitiveParameter] array $config, Closure $replace, array $within = []): array
    {
        $mapped = [];
        foreach ($config as $key => $value) {
            if ($key === 'password') {
                $mapped[$key] = $replace($value);

                continue;
            }

            if (!\is_array($value)) {
                $mapped[$key] = $value;

                continue;
            }

            $id           = ReflectionReference::fromArrayElement($config, $key)?->getId();
            $mapped[$key] = match (true) {
                $id === null                    => self::mapPasswords($value, $replace, $within),
                \in_array($id, $within, true) => [],
                default                         => self::mapPasswords($value, $replace, [...$within, $id]),
            };
        }

        return $mapped;
    }
}
