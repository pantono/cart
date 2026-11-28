<?php

namespace Pantono\Cart\Tests;

use Pantono\Cart\Exception\InsufficientStockException;
use Pantono\Cart\Model\Cart;
use Pantono\Cart\Model\CartItem;
use Pantono\Cart\Repository\ShoppingCartRepository;
use Pantono\Cart\ShoppingCart;
use Pantono\Customers\Customers;
use Pantono\Database\Adapter\Db;
use Pantono\Hydrator\Hydrator;
use Pantono\Products\Model\Product;
use Pantono\Products\Model\ProductVersion;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

class ShoppingCartStockTest extends TestCase
{
    public function testAvailabilityExcludesOwnHoldsAndReportsAllShortages(): void
    {
        $db = new class('pdo-sqlite:///:memory:') extends Db {
            public function foreignKeyChecks(bool $enabled): void {}
        };
        $db->getDoctrineConnection()->executeStatement('CREATE TABLE product (id INTEGER PRIMARY KEY, stock_holding INTEGER NOT NULL)');
        $db->getDoctrineConnection()->executeStatement('CREATE TABLE cart_stock_reservation (cart_id INTEGER, product_id INTEGER, quantity INTEGER, date_reserved TEXT, date_expires TEXT)');
        $db->getDoctrineConnection()->executeStatement('INSERT INTO product VALUES (1, 5), (2, 2)');
        $repository = new ShoppingCartRepository($db);
        $now = new \DateTimeImmutable();
        $repository->upsertStockReservation(1, 1, 2, $now, $now->modify('+1 hour'));
        $repository->upsertStockReservation(2, 1, 3, $now, $now->modify('+1 hour'));
        $service = new ShoppingCart($repository, $this->createStub(Hydrator::class), new EventDispatcher(), $this->createStub(Customers::class));
        $cart = new Cart();
        $cart->setId(1);
        $product = new Product();
        $product->setId(1);
        $product->setStockHolding(5);
        $product->setPublishedDraft(new ProductVersion());
        self::assertSame(2, $service->getAvailableStock($product, $cart));
        $item = new CartItem();
        $item->setProduct($product);
        $item->setQuantity(3);
        $unpublished = new Product();
        $unpublished->setId(2);
        $unpublished->setStockHolding(2);
        $item2 = new CartItem();
        $item2->setProduct($unpublished);
        $item2->setQuantity(1);
        $cart->setItems([$item, $item2]);
        try {
            $service->assertStockAvailable($cart);
            self::fail('Expected shortages');
        } catch (InsufficientStockException $e) {
            self::assertSame([
                ['product_id' => 1, 'requested' => 3, 'available' => 2],
                ['product_id' => 2, 'requested' => 1, 'available' => 0],
            ], $e->getShortages());
        }
        self::assertSame(2, $service->releaseExpiredReservations($now->modify('+1 hour')));
        self::assertSame(5, $service->getAvailableStock($product, $cart));
    }
}