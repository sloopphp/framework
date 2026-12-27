<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Foundation\Stub;

use Psr\Http\Message\ResponseInterface;
use Sloop\Error\DomainException;
use Sloop\Http\HttpStatus;

final class ThrowingController
{
    public function domain(): ResponseInterface
    {
        throw new DomainException('Order already shipped');
    }

    public function brokenText(): ResponseInterface
    {
        throw new DomainException("ファイルがありません: \xFF.txt", HttpStatus::Conflict);
    }

    public function generic(): ResponseInterface
    {
        throw new \RuntimeException('secret internal detail');
    }

    public function genericBrokenText(): ResponseInterface
    {
        throw new \RuntimeException("bad \xFF byte");
    }

    public function reflection(): ResponseInterface
    {
        throw new \ReflectionException('thrown by the action');
    }
}
