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
     * Replace the password of a pool config and of each replica entry.
     *
     * An entry without a password, or of a shape the validation rejects, is
     * left as it is.
     *
     * @param  array<string, mixed>  $config  Pool config
     * @param  Closure(mixed): mixed $replace Gives the new value of a password
     * @return array<string, mixed>
     */
    private static function mapPasswords(#[SensitiveParameter] array $config, Closure $replace): array
    {
        if (\array_key_exists('password', $config)) {
            $config['password'] = $replace($config['password']);
        }

        $replicas = $config['read'] ?? null;
        if (!\is_array($replicas)) {
            return $config;
        }

        foreach ($replicas as $index => $replica) {
            if (\is_array($replica) && \array_key_exists('password', $replica)) {
                $replica['password'] = $replace($replica['password']);
                $replicas[$index]    = $replica;
            }
        }
        $config['read'] = $replicas;

        return $config;
    }
}
