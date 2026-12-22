<?php

declare(strict_types=1);

namespace Sloop\Error;

use Psr\Log\LogLevel;
use Sloop\Http\HttpStatus;

/**
 * Business-logic exception for expected application-level errors.
 *
 * A Service returns its expected failures (not found, no permission, a
 * business rule broken) as values, and the controller turns them into a
 * response. Throw this inside Connection::transaction() when the failure
 * must undo the writes already made, and catch it outside the transaction
 * to return the failure. Left uncaught, it reaches the exception handler,
 * which logs it and answers with its status.
 *
 * Default: HTTP 422 / warning.
 */
class DomainException extends SloopException
{
    /**
     * HTTP status code for domain exceptions.
     *
     * @var int
     */
    #[\Override]
    public protected(set) int $statusCode = HttpStatus::UnprocessableEntity;

    /**
     * PSR-3 log level for domain exceptions.
     *
     * @var string
     */
    #[\Override]
    public protected(set) string $logLevel = LogLevel::WARNING;
}
