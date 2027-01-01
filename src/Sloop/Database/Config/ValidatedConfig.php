<?php

declare(strict_types=1);

namespace Sloop\Database\Config;

use SensitiveParameter;
use SensitiveParameterValue;

/**
 * Validated database connection configuration.
 *
 * Constructed only via ConnectionConfigResolver::validate(). Downstream
 * consumers (resolveDsn / resolvePdoOptions) accept this type so that
 * validated values are passed without runtime type checks. Carrying the
 * post-validation state in a typed object replaces ad-hoc array access
 * and assert() calls in the resolver.
 *
 * Constructed only by ConnectionConfigResolver, but exposed as the parameter
 * type of ReplicaSelector::pick(), so anyone implementing their own selection
 * strategy receives this type.
 *
 * The password is kept in a SensitiveParameterValue, so that a dump does not
 * show it. An object with a password therefore cannot be serialized.
 * var_export(), json_encode() and get_object_vars() read $password and do
 * show it.
 */
final class ValidatedConfig
{
    /**
     * The password in the wrapper that hides it from dumps (null when not required).
     *
     * @var SensitiveParameterValue|null
     */
    private readonly ?SensitiveParameterValue $sealedPassword;

    /**
     * Construct a fully validated single-connection definition.
     *
     * @param string            $driver                Database driver (currently only 'mysql')
     * @param string            $host                  Database host
     * @param int|null          $port                  Database port (null uses driver default)
     * @param string            $database              Database name
     * @param string|null       $username              Database user (null when not required)
     * @param string|null       $password              Database password (null when not required)
     * @param string|null       $charset               Connection charset (null lets the resolver apply its default)
     * @param string|null       $collation             Connection collation (null skips the COLLATE clause)
     * @param int|null          $connectTimeoutSeconds TCP connect timeout (null lets the resolver apply its default)
     * @param int|null          $readTimeoutSeconds    Seconds a read from the server may block before the connection is dropped (null leaves mysqlnd.net_read_timeout as it is)
     * @param array<int, mixed> $options               Caller-supplied PDO attribute overrides (int keys)
     */
    public function __construct(
        public readonly string $driver,
        public readonly string $host,
        public readonly ?int $port,
        public readonly string $database,
        public readonly ?string $username,
        #[SensitiveParameter]
        ?string $password,
        public readonly ?string $charset,
        public readonly ?string $collation,
        public readonly ?int $connectTimeoutSeconds,
        public readonly ?int $readTimeoutSeconds,
        public readonly array $options,
    ) {
        $this->sealedPassword = $password === null ? null : new SensitiveParameterValue($password);
    }

    /**
     * Database password (null when not required).
     *
     * @var string|null
     */
    public ?string $password {
        get => $this->unsealPassword();
    }

    /**
     * Take the password out of its wrapper.
     *
     * @return string|null
     */
    private function unsealPassword(): ?string
    {
        $password = $this->sealedPassword?->getValue();

        return \is_string($password) ? $password : null;
    }
}
