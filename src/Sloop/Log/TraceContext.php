<?php

declare(strict_types=1);

namespace Sloop\Log;

use Sloop\Support\Str;

/**
 * Per-request tracing context.
 *
 * Holds the W3C Trace Context identifiers (trace-id, span-id), the request
 * start timestamp, and a free-form extra bag for values that should be
 * injected into every log record. The application bootstraps a single
 * instance per request via the container.
 *
 * The framework never sets service-specific values (user id, session id,
 * etc.). Applications set those through the `set()` method from their own
 * middleware or controllers.
 *
 * The identifiers change only through `setParent()` and `startSpan()`, named
 * after OpenTelemetry's span builder: a middleware hands over the parent it
 * received from an upstream service, then starts the span of this request.
 * TracingMiddleware does both for the W3C `traceparent` header.
 *
 * Lifecycle: this object is scoped to a single HTTP request. In the
 * standard PHP-FPM / one-process-per-request model this is automatic —
 * the application and this object are built again for every request, so no
 * cross-request state can leak. An application that serves several requests
 * keeps the same object, and the identifiers, start time and `$extra` bag
 * carry over from one request to the next; nothing in the framework renews
 * them, as long-lived workers are not supported yet. The container binding
 * cannot be swapped for a fresh one either: the log processors hold the
 * instance created at startup.
 */
final class TraceContext
{
    /**
     * Pattern of a W3C trace-id: 32 lowercase hex characters and nothing else.
     *
     * @var string
     */
    private const string TRACE_ID_PATTERN = '/\A[0-9a-f]{32}\z/';

    /**
     * Pattern of a W3C span-id: 16 lowercase hex characters and nothing else.
     *
     * @var string
     */
    private const string SPAN_ID_PATTERN = '/\A[0-9a-f]{16}\z/';

    /**
     * W3C trace-id (32 lowercase hex characters).
     *
     * Taken from the upstream service through `setParent()`; otherwise the
     * one generated at construction.
     *
     * @var string
     */
    public private(set) string $traceId;

    /**
     * W3C span-id of this request (16 lowercase hex characters).
     *
     * Generated at construction and again by every `startSpan()`.
     *
     * @var string
     */
    public private(set) string $spanId;

    /**
     * Request start timestamp in seconds (microsecond precision).
     *
     * @var float
     */
    public readonly float $startedAt;

    /**
     * Additional key-value context to inject into log records.
     *
     * @var array<string, mixed>
     */
    public private(set) array $extra = [];

    /**
     * Create a new trace context.
     *
     * Generates an initial trace-id and span-id, which stay until a parent
     * is set or a span is started.
     *
     * @return void
     */
    public function __construct()
    {
        $this->traceId   = Str::randomHex(32);
        $this->spanId    = Str::randomHex(16);
        $this->startedAt = microtime(true);
    }

    /**
     * Set the parent this request continues: the trace and span of the upstream service that sent it.
     *
     * OpenTelemetry's remote parent. The trace-id is taken over; the span-id
     * of the parent is only checked, as this request starts a span of its
     * own (`startSpan()`). An identifier that is not a valid W3C one is not
     * taken and nothing changes, without an exception, as OpenTelemetry's
     * propagators do with a value they cannot read.
     *
     * @param  string $traceId W3C trace-id of the upstream trace: 32 lowercase hex characters, not all zero
     * @param  string $spanId  W3C span-id of the upstream span: 16 lowercase hex characters, not all zero
     * @return bool   True when both identifiers are valid and the trace-id is taken, false when nothing changed
     */
    public function setParent(string $traceId, string $spanId): bool
    {
        if (!self::isValidId($traceId, self::TRACE_ID_PATTERN) || !self::isValidId($spanId, self::SPAN_ID_PATTERN)) {
            return false;
        }

        $this->traceId = $traceId;

        return true;
    }

    /**
     * Start the span of this request: a new span-id within the current trace.
     *
     * @return void
     */
    public function startSpan(): void
    {
        $this->spanId = Str::randomHex(16);
    }

    /**
     * Whether an identifier matches its W3C pattern and is not all zero.
     *
     * @param  string $id      Identifier to check
     * @param  string $pattern Pattern of the identifier's form
     * @return bool
     */
    private static function isValidId(string $id, string $pattern): bool
    {
        return preg_match($pattern, $id) === 1 && trim($id, '0') !== '';
    }

    /**
     * Set an arbitrary context value for injection into log records.
     *
     * @param  string $key   Context key (used as extra array key)
     * @param  mixed  $value Context value
     * @return void
     */
    public function set(string $key, mixed $value): void
    {
        $this->extra[$key] = $value;
    }

    /**
     * Get elapsed time since request start in milliseconds.
     *
     * @return int
     */
    public function elapsedMs(): int
    {
        return (int) round((microtime(true) - $this->startedAt) * 1000);
    }
}
