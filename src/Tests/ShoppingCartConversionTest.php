<?php

namespace Pantono\Cart\Tests;

use Pantono\Cart\Model\Cart;
use Pantono\Cart\Model\CartItem;
use Pantono\Cart\Model\DeliveryCost;
use Pantono\Cart\Model\DeliveryGroup;
use Pantono\Cart\Model\Order;
use Pantono\Cart\Model\OrderLineItemType;
use Pantono\Cart\Repository\ShoppingCartRepository;
use Pantono\Cart\ShoppingCart;
use Pantono\Container\Container;
use Pantono\Container\StaticContainer;
use Pantono\Customers\Customers;
use Pantono\Database\Adapter\Db;
use Pantono\Hydrator\Hydrator;
use Pantono\Products\Model\Product;
use Pantono\Products\Model\ProductVatRate;
use Pantono\Products\Model\ProductVersion;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

class ShoppingCartConversionTest extends TestCase
{
    public function testLinkedOrderIsReturnedWithoutValidationOrEvents(): void
    {
        $db = new class('pdo-sqlite:///:memory:') extends Db {
            public function foreignKeyChecks(bool $enabled): void {}
        };
        $connection = $db->getDoctrineConnection();
        $connection->executeStatement('CREATE TABLE cart (id INTEGER PRIMARY KEY, order_id INTEGER)');
        $connection->executeStatement('INSERT INTO cart VALUES (1, 42)');
        $order = new Order();
        $hydrator = $this->createMock(Hydrator::class);
        $hydrator->expects(self::once())->method('lookupRecord')->with(Order::class, 42)->willReturn($order);
        $dispatcher = $this->createMock(EventDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $service = new ShoppingCart(new ShoppingCartRepository($db), $hydrator, $dispatcher, $this->createStub(Customers::class));
        $cart = new Cart();
        $cart->setId(1);
        self::assertSame($order, $service->convertCartToOrder($cart));
        self::assertFalse($connection->isTransactionActive());
    }
    public function testMissingSavedCartIsRejectedAndTransactionRolledBack(): void
    {
        $db = new class('pdo-sqlite:///:memory:') extends Db {
            public function foreignKeyChecks(bool $enabled): void {}
        };
        $connection = $db->getDoctrineConnection();
        $connection->executeStatement('CREATE TABLE cart (id INTEGER PRIMARY KEY, order_id INTEGER)');
        $service = new ShoppingCart(new ShoppingCartRepository($db), $this->createStub(Hydrator::class), new EventDispatcher(), $this->createStub(Customers::class));
        $cart = new Cart();
        $cart->setId(123);
        try {
            $service->convertCartToOrder($cart);
            self::fail('Expected missing cart failure');
        } catch (\RuntimeException $e) {
            self::assertSame('Cart no longer exists', $e->getMessage());
            self::assertFalse($connection->isTransactionActive());
        }
    }

    public function testGroupedFixedChargesUseProductVatAndMatchCartTotals(): void
    {
        $property = new \ReflectionProperty(StaticContainer::class, 'container');
        $previous = $property->getValue();
        $container = new Container();
        $container['config'] = null;
        StaticContainer::setContainer($container);
        try {
            $itemVat = new ProductVatRate();
            $itemVat->setRate(0.05);
            $bandVat = new ProductVatRate();
            $bandVat->setRate(0.2);
            $version = new ProductVersion();
            $version->setPrice(10);
            $version->setDeliveryPrice(4);
            $version->setVatRate($itemVat);
            $product = new Product();
            $product->setPublishedDraft($version);
            $item = new CartItem();
            $item->setProduct($product);
            $item->setQuantity(1);
            $cost = new DeliveryCost();
            $cost->setCost(10);
            $cost->setVatRate($bandVat);
            $cart = $this->getMockBuilder(Cart::class)->onlyMethods(['isValid'])->getMock();
            $cart->expects(self::atLeastOnce())->method('isValid')->willReturn(true);
            $cart->setForename('Test');
            $cart->setSurname('Customer');
            $cart->setEmail('test@example.com');
            $cart->setTelephone('123');
            $cart->setItems([$item]);
            $cart->setDeliveryGroups([new DeliveryGroup(null, null, [$item], deliveryCost: $cost)]);
            $hydrator = $this->createStub(Hydrator::class);
            $hydrator->method('lookupRecord')->willReturnCallback(function ($class, $id) {
                if ($class === OrderLineItemType::class) {
                    $type = new OrderLineItemType();
                    $type->setId($id);
                    $type->setDiscount(false);
                    return $type;
                }
                return null;
            });
            $service = new ShoppingCart($this->createStub(ShoppingCartRepository::class), $hydrator, new EventDispatcher(), $this->createStub(Customers::class));
            $order = $service->convertCartToOrder($cart);
            self::assertSame($itemVat, $order->getItems()[1]->getVatRate());
            self::assertSame($cart->getVat(), $order->getVatTotal());
            self::assertSame($cart->getGrandTotal(), $order->getGrandTotal());
            $cart->setDeliveryGroups([new DeliveryGroup(null, null, [$item])]);
            $order = $service->convertCartToOrder($cart);
            self::assertSame($itemVat, $order->getItems()[1]->getVatRate());
            self::assertSame($cart->getVat(), $order->getVatTotal());
            self::assertSame($cart->getGrandTotal(), $order->getGrandTotal());
        } finally {
            $property->setValue(null, $previous);
        }
    }
}
