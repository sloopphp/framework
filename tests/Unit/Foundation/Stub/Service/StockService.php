<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Foundation\Stub\Service;

use Sloop\Database\Connection;
use Sloop\Database\ConnectionManager;
use Sloop\Error\DomainException;

/**
 * A Service written as the docs recommend: a plain class that takes what it
 * needs in its constructor and returns expected failures as values.
 */
final readonly class StockService
{
    public function __construct(private ConnectionManager $db)
    {
    }

    public function stock(int $id): ?int
    {
        return self::stockIn($this->db->connection(), $id);
    }

    /**
     * Take stock from one item, or say why not.
     *
     * The shortage is found after the write, so it is thrown inside the
     * transaction to undo the write, and caught outside it to be returned.
     */
    public function reserve(int $id, int $quantity): int|ReserveFailure
    {
        if ($this->stock($id) === null) {
            return ReserveFailure::NotFound;
        }

        try {
            return $this->db->connection()->transaction(static function (Connection $db) use ($id, $quantity): int {
                $db->statement('UPDATE items SET stock = stock - ? WHERE id = ?', [$quantity, $id]);
                $left = self::stockIn($db, $id) ?? -1;
                if ($left < 0) {
                    throw new DomainException('out of stock');
                }

                return $left;
            });
        } catch (DomainException) {
            return ReserveFailure::OutOfStock;
        }
    }

    private static function stockIn(Connection $db, int $id): ?int
    {
        $stock = $db->query('SELECT stock FROM items WHERE id = ?', [$id])->first()['stock'] ?? null;

        return is_numeric($stock) ? (int) $stock : null;
    }
}
