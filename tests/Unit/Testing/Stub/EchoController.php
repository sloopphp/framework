<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Testing\Stub;

use Nyholm\Psr7\Response;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Sloop\Http\Request\Request;

final readonly class EchoController
{
    public function __construct(private ClockInterface $clock)
    {
    }

    public function show(Request $request): ResponseInterface
    {
        return new Response(200, [], json_encode([
            'query' => $request->psrRequest()->getQueryParams(),
            'body'  => $request->json(),
            'raw'   => (string) $request->psrRequest()->getBody(),
            'type'  => $request->header('Content-Type'),
            'form'  => $request->psrRequest()->getParsedBody(),
            'host'  => $request->header('Host'),
            'ip'    => $request->ip(),
        ], \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION));
    }

    public function year(): ResponseInterface
    {
        return new Response(200, [], $this->clock->now()->format('Y'));
    }

    public function fail(): ResponseInterface
    {
        throw new RuntimeException('broken');
    }
}
