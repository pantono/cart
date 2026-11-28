<?php

namespace Pantono\Cart\Tests;

use Pantono\Cart\Event\PostOrderItemsCancelledEvent;
use Pantono\Cart\Event\PreOrderSaveEvent;
use Pantono\Cart\Event\PostOrderSaveEvent;
use Pantono\Cart\Model\Order;
use Pantono\Cart\Model\OrderItemStatus;
use Pantono\Cart\Model\OrderLineItem;
use Pantono\Cart\Model\OrderLineItemType;
use Pantono\Cart\Model\OrderStatus;
use Pantono\Cart\Orders;
use Pantono\Cart\Repository\OrdersRepository;
use Pantono\Database\Adapter\Db;
use Pantono\Hydrator\Hydrator;
use Pantono\Products\Model\ProductVersion;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Pantono\Container\StaticContainer;
use Pantono\Container\Container;
use Pantono\Config\Config;
use Pantono\Config\File;

class OrderCancellationTest extends TestCase
{
    public function testCancellationEmitsSaveEventsAroundTargetedPersistence(): void
    {
        [$db, $repo, $line] = $this->fixture();
        $cancelled = new OrderItemStatus();
        $cancelled->setId(3);
        $cancelled->setCancelled(true);
        $cancelled->setDispatched(false);
        $previous = new Order();
        $previous->setId(42);
        $hydrator = $this->createStub(Hydrator::class);
        $hydrator->method('lookupAll')->willReturn([$cancelled]);
        $hydrator->method('lookupRecord')->willReturnCallback(function ($class, $id) use ($previous) {
            if ($class === Order::class) {
                return $previous;
            }
            $status = new OrderStatus();
            $status->setId($id);
            return $status;
        });
        $dispatcher = new EventDispatcher();
        $events = [];
        foreach ([PreOrderSaveEvent::class, PostOrderSaveEvent::class, PostOrderItemsCancelledEvent::class] as $class) {
            $dispatcher->addListener($class, function ($event) use (&$events, $db, $previous) {
                if ($event instanceof PreOrderSaveEvent || $event instanceof PostOrderSaveEvent) {
                    self::assertSame($previous, $event->getPrevious());
                }
                $events[] = [get_class($event), $db->fetchOne('SELECT status_id FROM order_line_item')];
            });
        }
        $order = new Order();
        $order->setId(42);
        $order->setItems([$line]);
        $service = new Orders($repo, $hydrator, $dispatcher);
        $service->cancelItems($order, [1], false);
        $service->cancelItems($order, [1], false);
        self::assertSame([[PreOrderSaveEvent::class, null], [PostOrderSaveEvent::class, 3], [PostOrderItemsCancelledEvent::class, 3]], $events);
        self::assertSame(2, (int)$db->fetchOne('SELECT deducted_stock_quantity FROM order_line_item'));
    }

    public function testSaveListenerFailureRollsBackCancellation(): void
    {
        [$db, $repo, $line] = $this->fixture();
        $cancelled = new OrderItemStatus();
        $cancelled->setId(3);
        $cancelled->setCancelled(true);
        $cancelled->setDispatched(false);
        $hydrator = $this->createStub(Hydrator::class);
        $hydrator->method('lookupAll')->willReturn([$cancelled]);
        $hydrator->method('lookupRecord')->willReturnCallback(function ($class, $id) {
            if ($class === Order::class) {
                return null;
            }
            $status = new OrderStatus();
            $status->setId($id);
            return $status;
        });
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(PostOrderSaveEvent::class, function () { throw new \RuntimeException('listener failed'); });
        $order = new Order();
        $order->setId(42);
        $order->setItems([$line]);
        try {
            (new Orders($repo, $hydrator, $dispatcher))->cancelItems($order, [1], false);
            self::fail('Listener failure should propagate');
        } catch (\RuntimeException $e) {
            self::assertSame('listener failed', $e->getMessage());
        }
        self::assertNull($db->fetchOne('SELECT status_id FROM order_line_item'));
        self::assertNull($db->fetchOne('SELECT status_id FROM "order"'));
        self::assertNull($line->getStatus());
        self::assertNull($order->getStatus());
    }

    public function testRestockIsBoundedAndRollbackIsAtomic(): void
    {
        [$db, $repo, $line] = $this->fixture();
        $service = new Orders($repo, $this->createStub(Hydrator::class), new EventDispatcher());
        $service->restockLineItem($line, 1, 'Return');
        self::assertSame(1, $line->getRestockedQuantity());
        self::assertSame(6, (int)$db->fetchOne('SELECT stock_holding FROM product'));
        try {
            $service->restockLineItem($line, 2);
            self::fail('Cannot restock more than was deducted');
        } catch (\InvalidArgumentException $e) {
            self::assertSame(6, (int)$db->fetchOne('SELECT stock_holding FROM product'));
        }
        $db->executeStatement('DROP TABLE product_stock_movement');
        try {
            $service->restockLineItem($line, 1);
            self::fail('Movement failure must roll back');
        } catch (\Doctrine\DBAL\Exception $e) {
            self::assertSame(1, (int)$db->fetchOne('SELECT restocked_quantity FROM order_line_item'));
            self::assertSame(6, (int)$db->fetchOne('SELECT stock_holding FROM product'));
        }
    }

    public function testCancellationIsRepeatSafeAndDispatchesEvent(): void
    {
        [$db, $repo, $line] = $this->fixture();
        $cancelled = new OrderItemStatus();
        $cancelled->setId(3);
        $cancelled->setCancelled(true);
        $cancelled->setDispatched(false);
        $hydrator = $this->createStub(Hydrator::class);
        $hydrator->method('lookupAll')->willReturn([$cancelled]);
        $hydrator->method('lookupRecord')->willReturnCallback(function ($class, $id) {
            if ($class === Order::class) {
                return null;
            }
            $status = new OrderStatus();
            $status->setId($id);
            return $status;
        });
        $dispatcher = new EventDispatcher();
        $events = [];
        $dispatcher->addListener(PostOrderItemsCancelledEvent::class, function ($event) use (&$events) { $events[] = $event; });
        $service = new Orders($repo, $hydrator, $dispatcher);
        $order = new Order();
        $order->setId(42);
        $order->setItems([$line]);
        self::assertSame([$line], $service->cancelItems($order, [1, 1], false, 'requested'));
        self::assertSame([], $service->cancelItems($order, [1], false));
        self::assertSame(3, (int)$db->fetchOne('SELECT status_id FROM order_line_item'));
        self::assertSame(4, (int)$db->fetchOne('SELECT status_id FROM "order"'));
        self::assertSame(5, (int)$db->fetchOne('SELECT stock_holding FROM product'));
        self::assertCount(1, $events);
        self::assertSame('requested', $events[0]->getReason());
        self::assertSame([$line], $events[0]->getItems());
    }

    public function testCancellationRestocksOnlyVerifiedDeductions(): void
    {
        [$db, $repo, $line] = $this->fixture();
        $cancelled = new OrderItemStatus();
        $cancelled->setId(3);
        $cancelled->setCancelled(true);
        $cancelled->setDispatched(false);
        $hydrator = $this->createStub(Hydrator::class);
        $hydrator->method('lookupAll')->willReturn([$cancelled]);
        $hydrator->method('lookupRecord')->willReturnCallback(function ($class, $id) {
            if ($class === Order::class) {
                return null;
            }
            $status = new OrderStatus();
            $status->setId($id);
            return $status;
        });
        $config = $this->createStub(Config::class);
        $config->method('getApplicationConfig')->willReturn(new File(['cart' => ['stock' => ['decrement_on_order' => true]]]));
        $container = new Container(['config' => $config]);
        try {
            $previous = StaticContainer::getContainer();
        } catch (\RuntimeException $e) {
            $previous = null;
        }
        StaticContainer::setContainer($container);
        try {
            $order = new Order();
            $order->setId(42);
            $order->setItems([$line]);
            $service = new Orders($repo, $hydrator, new EventDispatcher());
            self::assertSame([$line], $service->cancelItems($order, [1]));
            self::assertSame(2, $line->getRestockedQuantity());
            self::assertSame(7, (int)$db->fetchOne('SELECT stock_holding FROM product'));
            self::assertSame(2, (int)$db->fetchOne('SELECT value FROM product_stock_movement'));
            self::assertSame([], $service->cancelItems($order, [1]));
        } finally {
            if ($previous) {
                StaticContainer::setContainer($previous);
            } else {
                (new \ReflectionProperty(StaticContainer::class, 'container'))->setValue(null, null);
            }
        }
    }

    private function fixture(): array
    {
        $adapter = new class('pdo-sqlite:///:memory:') extends Db {
            public function foreignKeyChecks(bool $enabled): void {}
        };
        $db = $adapter->getDoctrineConnection();
        $db->executeStatement('CREATE TABLE "order" (id INTEGER PRIMARY KEY, status_id INTEGER)');
        $db->executeStatement('CREATE TABLE order_line_item (id INTEGER PRIMARY KEY, order_id INTEGER, status_id INTEGER, product_version_id INTEGER, quantity INTEGER, restocked_quantity INTEGER, deducted_stock_quantity INTEGER)');
        $db->executeStatement('CREATE TABLE product_version (id INTEGER PRIMARY KEY, product_id INTEGER)');
        $db->executeStatement('CREATE TABLE product (id INTEGER PRIMARY KEY, stock_holding INTEGER)');
        $db->executeStatement('CREATE TABLE product_stock_movement (product_id INTEGER, order_id INTEGER, date TEXT, value INTEGER, comments TEXT)');
        $db->executeStatement('INSERT INTO "order" VALUES (42, NULL)');
        $db->executeStatement('INSERT INTO product VALUES (7, 5)');
        $db->executeStatement('INSERT INTO product_version VALUES (8, 7)');
        $db->executeStatement('INSERT INTO order_line_item VALUES (1, 42, NULL, 8, 3, 0, 2)');
        $type = new OrderLineItemType();
        $type->setProduct(true);
        $version = new ProductVersion();
        $version->setProductId(7);
        $line = new OrderLineItem();
        $line->setId(1);
        $line->setOrderId(42);
        $line->setType($type);
        $line->setProductVersion($version);
        $line->setQuantity(3);
        $line->setStockDeductedQuantity(2);
        return [$db, new OrdersRepository($adapter), $line];
    }
}