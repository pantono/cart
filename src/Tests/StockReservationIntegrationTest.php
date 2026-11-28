<?php

namespace Pantono\Cart\Tests;

use Doctrine\DBAL\Exception as DatabaseException;
use Pantono\Cart\Repository\ShoppingCartRepository;
use Pantono\Database\Adapter\Db;
use PHPUnit\Framework\TestCase;

class StockReservationIntegrationTest extends TestCase
{
    public function testUpsertQuantitiesAndExpiryAreScopedCorrectly(): void
    {
        [$db, $repository] = $this->fixture();
        $now = new \DateTimeImmutable('2026-01-01 12:00:00');
        $later = $now->modify('+1 hour');
        $repository->upsertStockReservation(1, 1, 2, $now, $later);
        $repository->upsertStockReservation(1, 1, 3, $now, $later);
        $repository->upsertStockReservation(2, 1, 4, $now, $now);
        $repository->upsertStockReservation(1, 2, 5, $now, $later);

        self::assertSame(3, $repository->getActiveStockReservationsForProductId(1, null, $now));
        self::assertSame(0, $repository->getActiveStockReservationsForProductId(1, 1, $now));
        self::assertSame(5, $repository->getActiveStockReservationsForProductId(2, null, $now));
        self::assertSame(3, (int)$db->fetchOne('SELECT COUNT(*) FROM cart_stock_reservation'));
        self::assertSame(1, $repository->releaseExpiredReservations($now));
        $repository->upsertStockReservation(1, 1, 0, $now, $later);
        self::assertSame(1, (int)$db->fetchOne('SELECT COUNT(*) FROM cart_stock_reservation'));
        self::assertSame(5, $repository->getActiveStockReservationsForProductId(2, null, $now));
        self::assertSame(1, $repository->releaseExpiredReservations($later));
    }

    public function testFailedReplacementRollsBackPreviousReservation(): void
    {
        [$db, $repository] = $this->fixture();
        $now = new \DateTimeImmutable('2026-01-01 12:00:00');
        $later = $now->modify('+1 hour');
        $repository->upsertStockReservation(1, 1, 2, $now, $later);

        try {
            $repository->upsertStockReservation(1, 1, 6, $now, $later);
            self::fail('The database constraint must reject the replacement');
        } catch (DatabaseException $e) {
            self::assertSame(2, $repository->getActiveStockReservationsForProductId(1, null, $now));
            self::assertSame(1, (int)$db->fetchOne('SELECT COUNT(*) FROM cart_stock_reservation'));
            self::assertFalse($db->isTransactionActive());
        }
        $repository->upsertStockReservation(1, 1, 4, $now, $later);
        self::assertSame(4, $repository->getActiveStockReservationsForProductId(1, null, $now));
    }

    private function fixture(): array
    {
        $adapter = new class('pdo-sqlite:///:memory:') extends Db {
            public function foreignKeyChecks(bool $enabled): void {}
        };
        $db = $adapter->getDoctrineConnection();
        $db->executeStatement('CREATE TABLE product (id INTEGER PRIMARY KEY, stock_holding INTEGER NOT NULL)');
        $db->executeStatement('CREATE TABLE cart_stock_reservation (cart_id INTEGER NOT NULL, product_id INTEGER NOT NULL, quantity INTEGER NOT NULL CHECK (quantity <= 5), date_reserved TEXT NOT NULL, date_expires TEXT NOT NULL, UNIQUE (cart_id, product_id))');
        $db->executeStatement('INSERT INTO product VALUES (1, 10), (2, 10)');
        return [$db, new ShoppingCartRepository($adapter)];
    }
}
