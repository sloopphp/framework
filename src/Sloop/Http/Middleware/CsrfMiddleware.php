<?php

declare(strict_types=1);

namespace Sloop\Http\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Sloop\Http\HttpStatus;
use Sloop\Http\Response\ResponseFormatterInterface;

/**
 * Middleware that rejects cross-site requests with an unsafe method (CSRF protection).
 *
 * The request headers browsers set decide: Sec-Fetch-Site first, then Origin,
 * then Referer when Origin is missing. A request with none of them is rejected,
 * so the middleware belongs on routes that browsers call with cookies, not on
 * routes for clients that send no such headers. GET, HEAD, OPTIONS and TRACE
 * pass without a check.
 */
final readonly class CsrfMiddleware implements MiddlewareInterface
{
    /**
     * Methods RFC 9110 defines as safe; they pass without a check.
     *
     * @var list<string>
     */
    private const array SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS', 'TRACE'];

    /**
     * URL parts a Referer header may have; browsers leave out user info.
     *
     * @var list<string>
     */
    private const array REFERER_PARTS = ['scheme', 'host', 'port', 'path', 'query', 'fragment'];

    /**
     * URL parts a Host header has, read as //host[:port].
     *
     * @var list<string>
     */
    private const array HOST_PARTS = ['host', 'port'];

    /**
     * Origin of the application, or null to compare with the Host header.
     *
     * @var array{scheme: string, host: string, port: int|null}|null
     */
    private ?array $origin;

    /**
     * Origins allowed to send cross-site requests, keyed by their serialization.
     *
     * @var array<string, true>
     */
    private array $trustedOrigins;

    /**
     * Create the middleware.
     *
     * Each origin is written as scheme://host or scheme://host:port the way
     * browsers send the Origin header: an ASCII host (punycode for an
     * international name, four decimal parts for IPv4, compressed IPv6 in
     * hexadecimal) and no default port. The application's own origin uses http
     * or https; a trusted one may use another scheme (capacitor://localhost).
     *
     * @param  ResponseFormatterInterface $formatter      Formatter that builds the 403 response of a rejected request
     * @param  string|null                $origin         Origin of the application; null compares the host and port of the Host header instead
     * @param  list<string>               $trustedOrigins Origins allowed to send cross-site requests
     * @throws \InvalidArgumentException  If an origin is not written as above
     */
    public function __construct(private ResponseFormatterInterface $formatter, ?string $origin = null, array $trustedOrigins = [])
    {
        $this->origin = $origin === null ? null : Origin::configured($origin, true);

        $trusted = [];
        foreach ($trustedOrigins as $trustedOrigin) {
            $trusted[Origin::serialize(Origin::configured($trustedOrigin, false))] = true;
        }

        $this->trustedOrigins = $trusted;
    }

    /**
     * Answer a cross-site request with an unsafe method with a 403, otherwise pass it on.
     *
     * The 403 is returned, not thrown, so middleware outside this one (CORS
     * among them) still adds its headers to it, and it is not logged. The
     * response of a checked request, the 403 included, varies by
     * Sec-Fetch-Site and Origin, so both are added to its Vary header.
     *
     * @param  ServerRequestInterface  $request Incoming request
     * @param  RequestHandlerInterface $handler Next handler
     * @return ResponseInterface       The response of the next handler, or a 403 when the request is not shown to come from the application or a trusted origin
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (\in_array($request->getMethod(), self::SAFE_METHODS, true)) {
            return $handler->handle($request);
        }

        if (!$this->isAllowed($request)) {
            // Nothing the client sent is put in the message.
            return $this->withVary(
                $this->formatter->error('The request was rejected as a cross-site request.', HttpStatus::Forbidden),
            );
        }

        return $this->withVary($handler->handle($request));
    }

    /**
     * Decide whether a request with an unsafe method comes from the application or a trusted origin.
     *
     * @param  ServerRequestInterface $request Incoming request
     * @return bool
     */
    private function isAllowed(ServerRequestInterface $request): bool
    {
        $site = $request->getHeader('Sec-Fetch-Site');
        if ($site !== []) {
            return match ($site) {
                ['same-origin'], ['none']  => true,
                ['same-site'], ['cross-site'] => $this->isTrusted(self::singleOrigin($request, 'Origin', Origin::PARTS)),
                // Two values or one the specification does not define.
                default => false,
            };
        }

        $source = $request->hasHeader('Origin')
            ? self::singleOrigin($request, 'Origin', Origin::PARTS)
            : self::singleOrigin($request, 'Referer', self::REFERER_PARTS);

        return $this->isTrusted($source) || $this->isOwnOrigin($request, $source);
    }

    /**
     * Check whether the origin is one of the trusted origins.
     *
     * @param  array{scheme: string, host: string, port: int|null}|null $source Origin the request comes from
     * @return bool
     */
    private function isTrusted(?array $source): bool
    {
        return $source !== null && isset($this->trustedOrigins[Origin::serialize($source)]);
    }

    /**
     * Check whether the origin is the application's own.
     *
     * Without a configured origin the host and port are compared with the
     * Host header; the request does not tell the scheme.
     *
     * @param  ServerRequestInterface                                   $request Incoming request
     * @param  array{scheme: string, host: string, port: int|null}|null $source  Origin the request comes from
     * @return bool
     */
    private function isOwnOrigin(ServerRequestInterface $request, ?array $source): bool
    {
        if ($source === null) {
            return false;
        }

        if ($this->origin !== null) {
            return $source === $this->origin;
        }

        $host = $request->getHeader('Host');
        if (\count($host) !== 1) {
            return false;
        }

        $target = Origin::parse('//' . $host[0], self::HOST_PARTS);

        return $target !== null && $target['host'] === $source['host'] && $target['port'] === $source['port'];
    }

    /**
     * Read the origin of a header that must appear once.
     *
     * @param  ServerRequestInterface                                   $request Incoming request
     * @param  string                                                   $name    Header name (Origin or Referer)
     * @param  list<string>                                             $parts   URL parts the header may have
     * @return array{scheme: string, host: string, port: int|null}|null Null when the header is missing, repeated, "null", has no scheme and host or has another part
     */
    private static function singleOrigin(ServerRequestInterface $request, string $name, array $parts): ?array
    {
        $values = $request->getHeader($name);
        if (\count($values) !== 1) {
            return null;
        }

        $origin = Origin::parse($values[0], $parts);

        return $origin === null || $origin['scheme'] === '' ? null : $origin;
    }

    /**
     * Add Sec-Fetch-Site and Origin to the Vary header unless it already lists them.
     *
     * @param  ResponseInterface $response Response of the checked request
     * @return ResponseInterface
     */
    private function withVary(ResponseInterface $response): ResponseInterface
    {
        $listed = array_map(
            static fn (string $value): string => strtolower(trim($value)),
            explode(',', implode(',', $response->getHeader('Vary'))),
        );

        foreach (['Sec-Fetch-Site', 'Origin'] as $name) {
            if (!\in_array(strtolower($name), $listed, true)) {
                $response = $response->withAddedHeader('Vary', $name);
            }
        }

        return $response;
    }
}
