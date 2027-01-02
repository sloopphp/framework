<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Database\Stub;

use SensitiveParameterValue;
use Sloop\Database\Config\ValidatedConfig;
use Sloop\Database\Connection;
use Sloop\Database\Factory\ConnectionFactory;

/**
 * Test double that opens an in-memory SQLite connection and records the password it was given.
 *
 * The passwords are kept sealed, because this factory is part of the
 * ConnectionManager whose dump the tests look at.
 */
final class PasswordRecordingConnectionFactory implements ConnectionFactory
{
    /**
     * Passwords read from the configs, sealed, in call order.
     *
     * @var list<SensitiveParameterValue>
     */
    private array $passwords = [];

    /**
     * Record the password of the config and open a connection that ignores it.
     *
     * @param  ValidatedConfig $config     Validated config the manager passes to the factory
     * @param  string          $name       Pool name (unused)
     * @param  bool            $persistent Persistent flag (unused)
     * @return Connection
     */
    public function make(ValidatedConfig $config, string $name, bool $persistent): Connection
    {
        $this->passwords[] = new SensitiveParameterValue($config->password);

        return Connection::open('sqlite::memory:');
    }

    /**
     * Return the recorded passwords in call order.
     *
     * @return list<mixed>
     */
    public function passwords(): array
    {
        return array_map(static fn (SensitiveParameterValue $password): mixed => $password->getValue(), $this->passwords);
    }
}
