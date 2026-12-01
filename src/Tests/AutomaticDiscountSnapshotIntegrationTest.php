<?php

namespace Pantono\Cart\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Pantono\Authentication\Model\User;
use Pantono\Cart\Event\PostOrderSaveEvent;
use Pantono\Cart\Model\Cart;
use Pantono\Cart\Model\CartItem;
use Pantono\Cart\Model\Order;
use Pantono\Cart\Model\OrderLineItemType;
use Pantono\Cart\Orders;
use Pantono\Cart\Repository\ShoppingCartRepository;
use Pantono\Cart\ShoppingCart;
use Pantono\Container\Container;
use Pantono\Container\StaticContainer;
use Pantono\Customers\Customers;
use Pantono\Database\Adapter\Db;
use Pantono\Hydrator\Hydrator;
use Pantono\Locations\Model\Location;
use Pantono\Payments\Model\Payment;
use Pantono\Products\Model\Product;
use Pantono\Products\Model\ProductVatRate;
use Pantono\Products\Model\ProductVersion;
use Pantono\Products\ProductDiscounts;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

class AutomaticDiscountSnapshotIntegrationTest extends TestCase
{
    public function testSqliteSnapshotPaymentReloadAndOrder(): void
    {
        $this->exerciseSnapshot('pdo-sqlite:///:memory:', false);
    }

    public function testPostgresSnapshotPaymentReloadAndOrder(): void
    {
        $dsn = getenv('TEST_POSTGRES_DSN');
        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('Set TEST_POSTGRES_DSN to run the PostgreSQL integration test.');
        }
        $this->exerciseSnapshot($dsn, true);
    }

    private function exerciseSnapshot(string $dsn, bool $postgres): void
    {
        $connection = $this->connection($dsn, $postgres);
        $prefix = $_ENV['TABLE_PREFIX'] ?? null;
        unset($_ENV['TABLE_PREFIX']);
        $containerProperty = new \ReflectionProperty(StaticContainer::class, 'container');
        $previousContainer = $containerProperty->getValue();
        $container = new Container();
        $container['config'] = null;
        StaticContainer::setContainer($container);
        $adapter = new class($connection) extends Db {
            public function __construct(private Connection $connection) { parent::__construct(''); }
            public function getDoctrineConnection(): Connection { return $this->connection; }
            public function foreignKeyChecks(bool $enabled): void {}
        };
        $db = $adapter->getDoctrineConnection();
        try {
            $db->executeStatement('CREATE TEMPORARY TABLE cart (id INTEGER PRIMARY KEY, session_id TEXT, date_created TEXT, date_updated TEXT, delivery_speed_id INTEGER, user_id INTEGER, shipping_location_id INTEGER, billing_location_id INTEGER, forename TEXT, surname TEXT, email TEXT, telephone TEXT, order_id INTEGER, automatic_discount_snapshot TEXT)');
            $db->executeStatement('CREATE TEMPORARY TABLE cart_item (id INTEGER PRIMARY KEY, cart_id INTEGER, product_id INTEGER, quantity INTEGER, date_added TEXT)');
            $db->executeStatement('CREATE TEMPORARY TABLE cart_payment (cart_id INTEGER, payment_id INTEGER)');
            $db->executeStatement('CREATE TEMPORARY TABLE cart_code (cart_id INTEGER, code_id INTEGER, date_added TEXT)');
            $idColumn = $postgres ? 'SERIAL PRIMARY KEY' : 'INTEGER PRIMARY KEY';
            $db->executeStatement('CREATE TEMPORARY TABLE "order" (id ' . $idColumn . ', date_created TEXT, date_updated TEXT, reference TEXT, status_id INTEGER, delivery_location_id INTEGER, billing_location_id INTEGER, delivery_speed_id INTEGER, customer_id INTEGER, order_folder_id INTEGER, forename TEXT, surname TEXT, email TEXT, telephone TEXT, delivery_notes TEXT)');
            $db->executeStatement('CREATE TEMPORARY TABLE order_line_item (id ' . $idColumn . ', order_id INTEGER, type_id INTEGER, product_version_id INTEGER, status_id INTEGER, vat_rate_id INTEGER, quantity INTEGER, price REAL, description TEXT, estimated_delivery_date TEXT, date_dispatched TEXT, tracking_number TEXT, tracking_type TEXT, company_id INTEGER, commission_rate REAL, delivery_speed_id INTEGER, restocked_quantity INTEGER, deducted_stock_quantity INTEGER)');
            $db->executeStatement('CREATE TEMPORARY TABLE order_payment (order_id INTEGER, payment_id INTEGER)');
            $db->executeStatement('CREATE TEMPORARY TABLE order_flag (order_id INTEGER, flag_type_id INTEGER)');
            $db->executeStatement("INSERT INTO cart (id, session_id, user_id) VALUES (1, 'snapshot-session', 42)");
            $db->executeStatement("INSERT INTO cart_item (id, cart_id, product_id, quantity, date_added) VALUES (2, 1, 7, 2, '2026-01-01 00:00:00')");

            $repository = new ShoppingCartRepository($adapter);
            $cart = $this->cartFromRow($db->fetchAssociative('SELECT * FROM cart WHERE id = 1'), $db);
            $calls = 0;
            $cart->setAutomaticDiscountProvider(function () use (&$calls): array {
                $calls++;
                return [['cart_item_id' => 2, 'name' => 'Member saving', 'amount_net' => 5.0]];
            });
            $payment = new Payment();
            $payment->setId(33);
            $cart->addPayment($payment);
            $snapshot = $cart->getAutomaticDiscountSnapshot();
            self::assertNotNull($snapshot);
            self::assertSame(1, $calls);
            self::assertEquals([['cart_item_id' => 2, 'name' => 'Member saving', 'amount_net' => 5.0]], json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR)['discounts']);
            $repository->saveCart($cart);
            self::assertSame($snapshot, $db->fetchOne('SELECT automatic_discount_snapshot FROM cart WHERE id = 1'));
            self::assertSame(33, (int)$db->fetchOne('SELECT payment_id FROM cart_payment WHERE cart_id = 1'));

            $hydrator = $this->createStub(Hydrator::class);
            $hydrator->method('hydrate')->willReturnCallback(fn(string $class, ?array $row) => $row === null ? null : $this->cartFromRow($row, $db));
            $savedOrder = null;
            $hydrator->method('lookupRecord')->willReturnCallback(function (string $class, int $id) use (&$savedOrder) {
                if ($class === Order::class) {
                    return $savedOrder && $savedOrder->getId() === $id ? $savedOrder : null;
                }
                if ($class !== OrderLineItemType::class) {
                    return null;
                }
                $type = new OrderLineItemType();
                $type->setId($id);
                $type->setProduct($id === Orders::LINE_TYPE_PRODUCT);
                $type->setDelivery($id === Orders::LINE_TYPE_DELIVERY);
                $type->setDiscount($id === Orders::LINE_TYPE_DISCOUNT);
                return $type;
            });
            $dispatcher = new EventDispatcher();
            $dispatcher->addListener(PostOrderSaveEvent::class, function (PostOrderSaveEvent $event) use (&$savedOrder): void {
                $savedOrder = $event->getCurrent();
            });
            $service = new ShoppingCart($repository, $hydrator, $dispatcher, $this->createStub(Customers::class), $this->createStub(ProductDiscounts::class));
            $reloaded = $service->getCartFromPayment($payment);
            self::assertInstanceOf(Cart::class, $reloaded);
            self::assertNotSame($cart, $reloaded);
            self::assertCount(1, $reloaded->getPayments());
            self::assertSame(33, $reloaded->getPayments()[0]->getId());
            $reloaded->setAutomaticDiscountProvider(function (): array {
                self::fail('A valid persisted snapshot must not invoke the current provider');
            });
            self::assertSame($snapshot, $reloaded->getAutomaticDiscountSnapshot());
            self::assertEquals([['cart_item_id' => 2, 'name' => 'Member saving', 'amount_net' => 5.0]], $reloaded->getAutomaticDiscounts());
            self::assertSame(24.0, $reloaded->getGrandTotal());
            $order = $service->convertCartToOrder($reloaded);
            self::assertSame(24.0, $order->getGrandTotal());
            self::assertSame(33, $order->getPayments()[0]->getId());
            $discountLines = array_values(array_filter($order->getItems(), fn($line) => $line->getType()->isDiscount()));
            self::assertCount(1, $discountLines);
            self::assertSame('Member saving', $discountLines[0]->getDescription());
            self::assertSame(-5.0, $discountLines[0]->getLineTotal());
            $placed = $service->placeOrder($reloaded);
            self::assertNotNull($placed->getId());
            self::assertSame(24.0, $placed->getGrandTotal());
            self::assertSame($placed->getId(), (int)$db->fetchOne('SELECT order_id FROM cart WHERE id = 1'));
            self::assertSame(33, (int)$db->fetchOne('SELECT payment_id FROM order_payment WHERE order_id = ?', [$placed->getId()]));
            $storedDiscount = $db->fetchAssociative('SELECT * FROM order_line_item WHERE order_id = ? AND type_id = ?', [$placed->getId(), Orders::LINE_TYPE_DISCOUNT]);
            self::assertIsArray($storedDiscount);
            self::assertSame('Member saving', $storedDiscount['description']);
            self::assertSame(5.0, (float)$storedDiscount['price']);
            self::assertSame(1, (int)$storedDiscount['quantity']);
            self::assertSame(1, (int)$storedDiscount['vat_rate_id']);
            self::assertEqualsWithDelta(24.0, (float)$db->fetchOne('SELECT SUM((CASE WHEN type_id = ? THEN -ABS(price) ELSE price END) * quantity * 1.2) FROM order_line_item WHERE order_id = ?', [Orders::LINE_TYPE_DISCOUNT, $placed->getId()]), 0.00001);
            $reloaded->setOrder(null);
            self::assertSame($placed, $service->placeOrder($reloaded));
            self::assertSame(1, (int)$db->fetchOne('SELECT COUNT(*) FROM "order"'));
            self::assertSame(3, (int)$db->fetchOne('SELECT COUNT(*) FROM order_line_item WHERE order_id = ?', [$placed->getId()]));
            self::assertSame(1, (int)$db->fetchOne('SELECT COUNT(*) FROM order_line_item WHERE order_id = ? AND type_id = ?', [$placed->getId(), Orders::LINE_TYPE_DISCOUNT]));
            self::assertSame(1, (int)$db->fetchOne('SELECT COUNT(*) FROM order_payment WHERE order_id = ?', [$placed->getId()]));
            self::assertFalse($db->isTransactionActive());

            $reloaded->getItems()[0]->setQuantity(3);
            self::assertNull($reloaded->getAutomaticDiscountSnapshot());
            $reloaded->setAutomaticDiscountProvider(fn() => [['cart_item_id' => 2, 'name' => 'New offer', 'amount_net' => 1.0]]);
            $reloaded->snapshotAutomaticDiscounts();
            self::assertEquals('New offer', $reloaded->getAutomaticDiscounts()[0]['name']);
            $reloaded->setAutomaticDiscountSnapshot(null);
            self::assertNull($reloaded->getAutomaticDiscountSnapshot());
            $repository->saveCart($reloaded);
            self::assertNull($db->fetchOne('SELECT automatic_discount_snapshot FROM cart WHERE id = 1'));
            self::assertNull($this->cartFromRow($db->fetchAssociative('SELECT * FROM cart WHERE id = 1'), $db)->getAutomaticDiscountSnapshot());
            $unknown = new Payment();
            $unknown->setId(999);
            self::assertNull($service->getCartFromPayment($unknown));
        } finally {
            $db->close();
            $containerProperty->setValue(null, $previousContainer);
            if ($prefix !== null) {
                $_ENV['TABLE_PREFIX'] = $prefix;
            } else {
                unset($_ENV['TABLE_PREFIX']);
            }
        }
    }

    private function connection(string $dsn, bool $postgres): Connection
    {
        if (str_starts_with($dsn, 'pgsql:')) {
            $params = ['driver' => 'pdo_pgsql'];
            foreach (explode(';', substr($dsn, 6)) as $part) {
                if ($part !== '') {
                    [$key, $value] = explode('=', $part, 2);
                    $params[trim($key)] = trim($value);
                }
            }
        } else {
            $params = (new DsnParser(['postgres' => 'pdo_pgsql', 'postgresql' => 'pdo_pgsql']))->parse($dsn);
        }
        if ($postgres && ($params['driver'] ?? null) !== 'pdo_pgsql') {
            throw new \InvalidArgumentException('TEST_POSTGRES_DSN must specify PostgreSQL');
        }
        return DriverManager::getConnection($params);
    }

    private function cartFromRow(array $row, Connection $db): Cart
    {
        $itemRow = $db->fetchAssociative('SELECT * FROM cart_item WHERE cart_id = ?', [$row['id']]);
        $vat = new ProductVatRate();
        $vat->setId(1);
        $vat->setRate(0.2);
        $version = new ProductVersion();
        $version->setId(11);
        $version->setPrice(12.5);
        $version->setDeliveryPrice(0);
        $version->setVatRate($vat);
        $product = new Product();
        $product->setId((int)$itemRow['product_id']);
        $product->setPublishedDraft($version);
        $item = new CartItem();
        $item->setId((int)$itemRow['id']);
        $item->setCartId((int)$itemRow['cart_id']);
        $item->setProduct($product);
        $item->setQuantity((int)$itemRow['quantity']);
        $item->setDateAdded(new \DateTimeImmutable($itemRow['date_added']));
        $user = new User();
        $user->setId((int)$row['user_id']);
        $location = new Location();
        $location->setId(3);
        $cart = new Cart();
        $cart->setId((int)$row['id']);
        $cart->setSessionId($row['session_id']);
        $cart->setDateCreated(new \DateTimeImmutable('2026-01-01'));
        $cart->setDateUpdated(new \DateTimeImmutable('2026-01-01'));
        $cart->setUser($user);
        $cart->setBillingLocation($location);
        $cart->setShippingLocation($location);
        $cart->setForename('Test');
        $cart->setSurname('Customer');
        $cart->setEmail('test@example.com');
        $cart->setTelephone('123');
        $cart->setItems([$item]);
        $payments = [];
        foreach ($db->fetchFirstColumn('SELECT payment_id FROM cart_payment WHERE cart_id = ?', [$row['id']]) as $paymentId) {
            $payment = new Payment();
            $payment->setId((int)$paymentId);
            $payments[] = $payment;
        }
        $cart->setPayments($payments);
        $cart->setAutomaticDiscountSnapshot($row['automatic_discount_snapshot']);
        return $cart;
    }
}