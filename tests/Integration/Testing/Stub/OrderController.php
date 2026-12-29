<?php

declare(strict_types=1);

namespace Sloop\Tests\Integration\Testing\Stub;

use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Sloop\Database\Connection;
use Sloop\Database\ConnectionManager;
use Sloop\Http\Request\Request;

final readonly class OrderController
{
    public function __construct(private ConnectionManager $db)
    {
    }

    public function store(Request $request): ResponseInterface
    {
        $name = $request->input('name', '');
        $this->db->connection()->transaction(
            static fn (Connection $db): int => $db->statement('INSERT INTO testing_orders (name) VALUES (?)', [$name]),
        );

        return new Response(201, [], json_encode(['name' => $name], \JSON_THROW_ON_ERROR));
    }
}
