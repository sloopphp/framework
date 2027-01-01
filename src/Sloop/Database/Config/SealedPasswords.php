<?php

declare(strict_types=1);

namespace Sloop\Database\Config;

use SensitiveParameter;
use SensitiveParameterValue;

/**
 * Wraps the passwords of a raw pool config, so that a dump of what keeps the config does not show them.
 *
 * The rest, such as the host, stays readable, as it is what a dump is read
 * for. A config that is not an array, and an array below the depth of a pool
 * config, is wrapped whole.
 *
 * @internal
 */
final class SealedPasswords
{
    /**
     * How many arrays down the result stays readable: `read`, a replica entry in it, and the `options` of the entry.
     *
     * An array below that is wrapped whole, without looking into it. So a
     * password there is hidden too, and an array that holds itself ends here.
     *
     * @var int
     */
    private const int DEPTH = 3;

    /**
     * Wrap every value under a `password` key, and every array below DEPTH.
     *
     * A null password stays null, so a dump tells a missing password from a
     * hidden one.
     *
     * A config that is not an array, such as a URL, is wrapped whole. It does
     * not fail here but when its connection is used: one that is not used must
     * not stop the others.
     *
     * @param  mixed                                                            $config Raw pool config
     * @return ($config is array<string, mixed> ? array<string, mixed> : mixed)
     */
    public static function seal(#[SensitiveParameter] mixed $config): mixed
    {
        return match (true) {
            \is_array($config) => self::sealArray($config, self::DEPTH),
            $config === null   => null,
            default            => new SensitiveParameterValue($config),
        };
    }

    /**
     * Undo seal().
     *
     * @param  array<string, mixed> $config Pool config from seal()
     * @return array<string, mixed>
     */
    public static function unseal(#[SensitiveParameter] array $config): array
    {
        return self::unsealArray($config);
    }

    /**
     * Wrap what has to be hidden in an array of the config.
     *
     * The result is built anew instead of writing into the array: an entry that
     * is a PHP reference would change the config of the caller too.
     *
     * @template TKey of array-key
     * @param  array<TKey, mixed> $config Pool config, or an array in it
     * @param  int                $depth  How many arrays further down stay readable
     * @return array<TKey, mixed>
     */
    private static function sealArray(#[SensitiveParameter] array $config, int $depth): array
    {
        $sealed = [];
        foreach ($config as $key => $value) {
            $sealed[$key] = match (true) {
                // Wrapped once more, so that unseal() gives it back as it was written.
                $value instanceof SensitiveParameterValue => new SensitiveParameterValue($value),
                $key === 'password'                       => $value === null ? null : new SensitiveParameterValue($value),
                !\is_array($value)                        => $value,
                $depth === 0                              => new SensitiveParameterValue($value),
                default                                   => self::sealArray($value, $depth - 1),
            };
        }

        return $sealed;
    }

    /**
     * Undo sealArray().
     *
     * @template TKey of array-key
     * @param  array<TKey, mixed> $config Array from sealArray()
     * @return array<TKey, mixed>
     */
    private static function unsealArray(array $config): array
    {
        $raw = [];
        foreach ($config as $key => $value) {
            $raw[$key] = match (true) {
                $value instanceof SensitiveParameterValue => $value->getValue(),
                \is_array($value)                         => self::unsealArray($value),
                default                                   => $value,
            };
        }

        return $raw;
    }
}
