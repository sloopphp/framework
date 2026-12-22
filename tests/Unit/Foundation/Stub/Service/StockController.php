<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Foundation\Stub\Service;

use Psr\Http\Message\ResponseInterface;
use Sloop\Http\Controller\Controller;
use Sloop\Http\HttpStatus;
use Sloop\Http\Response\ResponseFormatterInterface;

final class StockController extends Controller
{
    public function __construct(
        ResponseFormatterInterface $formatter,
        private readonly StockService $stock,
    ) {
        parent::__construct($formatter);
    }

    public function show(int $id): ResponseInterface
    {
        $stock = $this->stock->stock($id);
        if ($stock === null) {
            return $this->response()->error('Item not found', HttpStatus::NotFound);
        }

        return $this->response(['stock' => $stock])->json();
    }

    public function reserve(int $id, int $quantity, StockService $stock): ResponseInterface
    {
        $left = $stock->reserve($id, $quantity);
        if ($left instanceof ReserveFailure) {
            return match ($left) {
                ReserveFailure::NotFound   => $this->response()->error('Item not found', HttpStatus::NotFound),
                ReserveFailure::OutOfStock => $this->response()->error('Out of stock', HttpStatus::Conflict),
            };
        }

        return $this->response(['stock' => $left])->json();
    }
}
