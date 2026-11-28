<?php

namespace Pantono\Cart\Tests;

use Pantono\Cart\Event\PostOrderSaveEvent;
use Pantono\Cart\Model\Cart;
use Pantono\Cart\Model\CartItem;
use Pantono\Cart\Model\Order;
use Pantono\Cart\Model\OrderLineItemType;
use Pantono\Cart\Repository\ShoppingCartRepository;
use Pantono\Cart\ShoppingCart;
use Pantono\Container\Container;
use Pantono\Container\StaticContainer;
use Pantono\Customers\Customers;
use Pantono\Database\Adapter\Db;
use Pantono\Hydrator\Hydrator;
use Pantono\Locations\Model\Location;
use Pantono\Products\Model\Product;
use Pantono\Products\Model\ProductVatRate;
use Pantono\Products\Model\ProductVersion;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

class PlaceOrderIntegrationTest extends TestCase
{
    public function testPlaceOrderTwicePersistsOneOrderAndItsLines(): void
    {
        $property = new \ReflectionProperty(StaticContainer::class, 'container');
        $previous = $property->getValue();
        $container = new Container();
        $container['config'] = null;
        StaticContainer::setContainer($container);
        try {
            $adapter = new class('pdo-sqlite:///:memory:') extends Db {
                public function foreignKeyChecks(bool $enabled): void {}
            };
            $db = $adapter->getDoctrineConnection();
            $db->executeStatement('CREATE TABLE cart (id INTEGER PRIMARY KEY, session_id TEXT, date_created TEXT, date_updated TEXT, delivery_speed_id INTEGER, user_id INTEGER, shipping_location_id INTEGER, billing_location_id INTEGER, forename TEXT, surname TEXT, email TEXT, telephone TEXT, order_id INTEGER)');
            $db->executeStatement('CREATE TABLE cart_item (id INTEGER PRIMARY KEY, cart_id INTEGER, product_id INTEGER, quantity INTEGER, date_added TEXT)');
            $db->executeStatement('CREATE TABLE cart_payment (cart_id INTEGER, payment_id INTEGER)');
            $db->executeStatement('CREATE TABLE cart_code (cart_id INTEGER, code_id INTEGER, date_added TEXT)');
            $db->executeStatement('CREATE TABLE "order" (id INTEGER PRIMARY KEY, date_created TEXT, date_updated TEXT, reference TEXT, status_id INTEGER, delivery_location_id INTEGER, billing_location_id INTEGER, delivery_speed_id INTEGER, customer_id INTEGER, order_folder_id INTEGER, forename TEXT, surname TEXT, email TEXT, telephone TEXT, delivery_notes TEXT)');
            $db->executeStatement('CREATE TABLE order_line_item (id INTEGER PRIMARY KEY, order_id INTEGER, type_id INTEGER, product_version_id INTEGER, status_id INTEGER, vat_rate_id INTEGER, quantity INTEGER, price REAL, estimated_delivery_date TEXT, date_dispatched TEXT, tracking_number TEXT, tracking_type TEXT, company_id INTEGER, commission_rate REAL, delivery_speed_id INTEGER, restocked_quantity INTEGER, deducted_stock_quantity INTEGER)');
            $db->executeStatement('CREATE TABLE order_payment (order_id INTEGER, payment_id INTEGER)');
            $db->executeStatement('CREATE TABLE order_flag (order_id INTEGER, flag_type_id INTEGER)');
            $db->executeStatement("INSERT INTO cart (id, session_id) VALUES (1, 'session')");

            $version = new ProductVersion();
            $version->setId(11);
            $version->setPrice(12.5);
            $version->setDeliveryPrice(4);
            $vat = new ProductVatRate();
            $vat->setRate(0.2);
            $version->setVatRate($vat);
            $product = new Product();
            $product->setId(7);
            $product->setPublishedDraft($version);
            $item = new CartItem();
            $item->setProduct($product);
            $item->setQuantity(2);
            $item->setDateAdded(new \DateTimeImmutable());
            $location = new Location();
            $location->setId(3);
            $cart = new Cart();
            $cart->setId(1);
            $cart->setSessionId('session');
            $cart->setDateCreated(new \DateTimeImmutable());
            $cart->setDateUpdated(new \DateTimeImmutable());
            $cart->setForename('Test');
            $cart->setSurname('Customer');
            $cart->setEmail('test@example.com');
            $cart->setTelephone('123');
            $cart->setBillingLocation($location);
            $cart->setShippingLocation($location);
            $cart->setItems([$item]);

            $savedOrder = null;
            $hydrator = $this->createStub(Hydrator::class);
            $hydrator->method('lookupRecord')->willReturnCallback(function ($class, $id) use (&$savedOrder) {
                if ($class === Order::class) {
                    return $savedOrder && $savedOrder->getId() === $id ? $savedOrder : null;
                }
                if ($class === OrderLineItemType::class) {
                    $type = new OrderLineItemType();
                    $type->setId($id);
                    return $type;
                }
                return null;
            });
            $dispatcher = new EventDispatcher();
            $dispatcher->addListener(PostOrderSaveEvent::class, function ($event) use (&$savedOrder) {
                $savedOrder = $event->getCurrent();
            });
            $service = new ShoppingCart(new ShoppingCartRepository($adapter), $hydrator, $dispatcher, $this->createStub(Customers::class));
            $first = $service->placeOrder($cart);
            $cart->setOrder(null);
            $second = $service->placeOrder($cart);

            self::assertNotNull($first->getId());
            self::assertSame($first, $second);
            self::assertSame($first->getId(), (int)$db->fetchOne('SELECT order_id FROM cart WHERE id = 1'));
            self::assertSame(1, (int)$db->fetchOne('SELECT COUNT(*) FROM "order"'));
            self::assertSame(2, (int)$db->fetchOne('SELECT COUNT(*) FROM order_line_item WHERE order_id = ?', [$first->getId()]));
            self::assertSame(2, (int)$db->fetchOne('SELECT quantity FROM order_line_item WHERE order_id = ? AND product_version_id = ? AND price = ?', [$first->getId(), 11, 12.5]));
            self::assertFalse($db->isTransactionActive());
        } finally {
            $property->setValue(null, $previous);
        }
    }
}
