<?php

namespace Pantono\Cart\Tests;

use Pantono\Cart\Repository\ShoppingCartRepository;
use Pantono\Cart\Exception\InsufficientStockException;
use Pantono\Cart\Command\ReleaseExpiredHolds;
use Pantono\Database\Adapter\Db;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class StockRepositoryTest extends TestCase
{
    public function testReservationsAndAtomicStockMovement(): void
    {
        $db = new class('pdo-sqlite:///:memory:') extends Db {
            public function foreignKeyChecks(bool $enabled): void {}
        };
        $connection = $db->getDoctrineConnection();
        $connection->executeStatement('CREATE TABLE product (id INTEGER PRIMARY KEY, stock_holding INTEGER NOT NULL)');
        $connection->executeStatement('CREATE TABLE cart_stock_reservation (cart_id INTEGER, product_id INTEGER, quantity INTEGER, date_reserved TEXT, date_expires TEXT)');
        $connection->executeStatement('CREATE TABLE product_stock_movement (product_id INTEGER, order_id INTEGER NOT NULL, date TEXT, value INTEGER, comments TEXT)');
        $connection->executeStatement('INSERT INTO product VALUES (1, 10)');
        $repo = new ShoppingCartRepository($db);
        $now = new \DateTimeImmutable('2026-01-01 12:00:00');
        $future = $now->modify('+1 hour');
        $repo->upsertStockReservation(1, 1, 2, $now, $future);
        $repo->upsertStockReservation(1, 1, 3, $now, $future);
        $repo->upsertStockReservation(2, 1, 4, $now, $future);
        self::assertSame(7, $repo->getActiveStockReservationsForProductId(1, null, $now));
        self::assertSame(4, $repo->getActiveStockReservationsForProductId(1, 1, $now));
        self::assertSame(0, $repo->getActiveStockReservationsForProductId(1, null, $future));
        self::assertTrue($repo->decrementStock(1, 6, 42, 'ABC'));
        self::assertFalse($repo->decrementStock(1, 5, 42, 'ABC'));
        self::assertSame(4, (int)$connection->fetchOne('SELECT stock_holding FROM product WHERE id = 1'));
        self::assertSame(-6, (int)$connection->fetchOne('SELECT value FROM product_stock_movement'));
        $repo->beginTransaction();
        self::assertTrue($repo->decrementStock(1, 5, 42, 'ABC', true));
        $repo->rollback();
        self::assertSame(4, (int)$connection->fetchOne('SELECT stock_holding FROM product WHERE id = 1'));
        self::assertSame(1, (int)$connection->fetchOne('SELECT COUNT(*) FROM product_stock_movement'));
        self::assertSame(2, $repo->releaseExpiredReservations($future));
        self::assertSame(0, $repo->releaseExpiredReservations($future));
        $repo->upsertStockReservation(1, 1, 1, $now, $future);
        $command = new CommandTester(new ReleaseExpiredHolds($repo));
        self::assertSame(0, $command->execute([]));
        self::assertSame("1\n", $command->getDisplay());
        $exception = new InsufficientStockException([3 => ['product_id' => 1, 'requested' => 5, 'available' => 4]]);
        self::assertSame(1, $exception->getProductId());
        self::assertSame(4, $exception->getAvailable());
    }
}