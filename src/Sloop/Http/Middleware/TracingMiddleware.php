<?php

declare(strict_types=1);

namespace Sloop\Http\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Sloop\Log\TraceContext;

/**
 * W3C Trace Context middleware.
 *
 * Parses the incoming `traceparent` header and sets it as the parent of the
 * shared TraceContext so that downstream log records carry the upstream
 * trace-id. When the header is missing or invalid the context keeps the
 * trace-id it already has: the one generated with it, or one a middleware
 * before this one set. Always starts a new span for this request and
 * propagates both identifiers back to the client via the response
 * `traceparent` header.
 *
 * The `tracestate` header is passed through unchanged when present so that
 * vendor-specific metadata reaches downstream services.
 *
 * Spec: https://www.w3.org/TR/trace-context/
 */
final readonly class TracingMiddleware implements MiddlewareInterface
{
    /**
     * W3C traceparent format regex.
     *
     * version(2 hex) - trace-id(32 hex) - parent-id(16 hex) - flags(2 hex)
     *
     * @var string
     */
    private const string TRACEPARENT_REGEX = '/^([0-9a-f]{2})-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})$/';

    /**
     * Trace flag indicating the request is sampled.
     *
     * @var string
     */
    private const string SAMPLED_FLAG = '01';

    /**
     * W3C version used when generating outbound traceparent headers.
     *
     * @var string
     */
    private const string CURRENT_VERSION = '00';

    /**
     * Create a new tracing middleware.
     *
     * @param TraceContext $context Shared trace context updated per request
     */
    public function __construct(private TraceContext $context)
    {
    }

    /**
     * Update the trace context from the incoming traceparent header and
     * propagate the active trace back to the response.
     *
     * @param  ServerRequestInterface  $request Incoming request
     * @param  RequestHandlerInterface $handler Next handler in the stack
     * @return ResponseInterface
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $parent = $this->extractParent($request->getHeaderLine('traceparent'));

        // An all-zero trace-id or parent-id is refused by setParent(), which leaves the context as it was.
        if ($parent !== null) {
            $this->context->setParent($parent[0], $parent[1]);
        }

        // Always start a span of this request, under the parent when one was taken.
        $this->context->startSpan();

        $response = $handler->handle($request);

        $response = $response->withHeader(
            'traceparent',
            self::CURRENT_VERSION . '-' . $this->context->traceId . '-' . $this->context->spanId . '-' . self::SAMPLED_FLAG,
        );

        $tracestate = $request->getHeaderLine('tracestate');
        if ($tracestate !== '') {
            $response = $response->withHeader('tracestate', $tracestate);
        }

        return $response;
    }

    /**
     * Extract the trace-id and parent-id from the traceparent header value.
     *
     * Returns null when the header is missing, malformed, or uses the
     * unsupported `ff` version. An all-zero trace-id or parent-id is
     * returned as read; TraceContext::setParent() refuses it.
     *
     * @param  string                     $header Raw traceparent header value (may be empty)
     * @return array{string, string}|null The trace-id and the parent-id, or null if the header cannot be read
     */
    private function extractParent(string $header): ?array
    {
        if ($header === '') {
            return null;
        }

        if (preg_match(self::TRACEPARENT_REGEX, $header, $matches) !== 1) {
            return null;
        }

        [, $version, $traceId, $parentId] = $matches;

        if ($version === 'ff') {
            return null;
        }

        return [$traceId, $parentId];
    }
}
