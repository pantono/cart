<?php

namespace Pantono\Cart\Tests;

use Pantono\Cart\Event\PreCartSaveEvent;
use Pantono\Cart\Event\PostCartSaveEvent;
use Pantono\Cart\Events\CheckCartSpeed;
use Pantono\Cart\Model\Cart;
use Pantono\Cart\Model\DeliveryGroup;
use Pantono\Cart\Model\DeliverySpeed;
use Pantono\Cart\Repository\ShoppingCartRepository;
use Pantono\Container\Container;
use Pantono\Container\StaticContainer;
use Pantono\Database\Adapter\Db;
use PHPUnit\Framework\TestCase;

class CheckCartSpeedTest extends TestCase
{
    private mixed $previousContainer;

    protected function setUp(): void
    {
        $property = new \ReflectionProperty(StaticContainer::class, 'container');
        $this->previousContainer = $property->getValue();
        $container = new Container();
        $container['config'] = null;
        StaticContainer::setContainer($container);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(StaticContainer::class, 'container'))->setValue(null, $this->previousContainer);
    }
    public function testSelectsFirstSpeedForEachGroupAndKeepsValidSelection(): void
    {
        $first = new DeliverySpeed();
        $first->setId(1);
        $second = new DeliverySpeed();
        $second->setId(2);
        $cart = new Cart();
        $cart->setDeliveryGroups([
            new DeliveryGroup(null, null, [], [$first]),
            new DeliveryGroup(42, null, [], [$first, $second], $second),
            new DeliveryGroup(43, null, [], []),
        ]);
        $event = new PreCartSaveEvent();
        $event->setCurrent($cart);
        $subscriber = new CheckCartSpeed($this->createStub(ShoppingCartRepository::class));
        $subscriber->checkSpeed($event);

        self::assertSame($first, $cart->getDeliverySpeed());
        self::assertSame($first, $cart->getDeliveryGroups()[0]->getSelectedSpeed());
        self::assertSame($second, $cart->getDeliveryGroups()[1]->getSelectedSpeed());
        self::assertNull($cart->getDeliveryGroups()[2]->getSelectedSpeed());
    }

    public function testUnsavedCartWithoutGroupsRetainsLegacyBehavior(): void
    {
        $speed = new DeliverySpeed();
        $speed->setId(1);
        $cart = new Cart();
        $cart->setAvailableSpeeds([$speed]);
        $event = new PreCartSaveEvent();
        $event->setCurrent($cart);
        (new CheckCartSpeed($this->createStub(ShoppingCartRepository::class)))->checkSpeed($event);
        self::assertSame($speed, $cart->getDeliverySpeed());
    }

    public function testInvalidSelectionIsReplacedAndAbsentDefaultIsCleared(): void
    {
        $old = new DeliverySpeed();
        $old->setId(1);
        $new = new DeliverySpeed();
        $new->setId(2);
        $cart = new Cart();
        $cart->setDeliverySpeed($old);
        $cart->setDeliveryGroups([new DeliveryGroup(42, null, [], [$new], $old)]);
        $event = new PreCartSaveEvent();
        $event->setCurrent($cart);
        (new CheckCartSpeed($this->createStub(ShoppingCartRepository::class)))->checkSpeed($event);
        self::assertSame($new, $cart->getDeliveryGroups()[0]->getSelectedSpeed());
        self::assertNull($cart->getDeliverySpeed());
    }

    public function testPostSaveReplacesSelectionsAndRemovesStaleGroups(): void
    {
        $speed = new DeliverySpeed();
        $speed->setId(7);
        $cart = new Cart();
        $cart->setId(12);
        $cart->setDeliveryGroups([new DeliveryGroup(42, null, [], [$speed], $speed)]);
        $db = new class('pdo-sqlite:///:memory:') extends Db {
            public function foreignKeyChecks(bool $enabled): void {}
        };
        $prefix = isset($_ENV['TABLE_PREFIX']) ? $_ENV['TABLE_PREFIX'] . '_' : '';
        $connection = $db->getDoctrineConnection();
        $connection->executeStatement('CREATE TABLE ' . $prefix . 'cart (id INTEGER PRIMARY KEY)');
        $connection->executeStatement('CREATE TABLE ' . $prefix . 'cart_delivery_selection (cart_id INTEGER, group_key TEXT, company_id INTEGER, delivery_speed_id INTEGER)');
        $connection->executeStatement('INSERT INTO ' . $prefix . 'cart VALUES (12)');
        $connection->executeStatement("INSERT INTO " . $prefix . "cart_delivery_selection VALUES (12, 'company:99', 99, 2)");
        $repository = new ShoppingCartRepository($db);
        $event = new PostCartSaveEvent();
        $event->setCurrent($cart);
        (new CheckCartSpeed($repository))->saveSelections($event);
        self::assertSame([['cart_id' => 12, 'group_key' => 'company:42', 'company_id' => 42, 'delivery_speed_id' => 7]], $connection->fetchAllAssociative('SELECT * FROM ' . $prefix . 'cart_delivery_selection'));
    }
}