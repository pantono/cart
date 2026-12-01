<?php

namespace Pantono\Cart\Tests;

use Pantono\Authentication\Model\User;
use Pantono\Cart\Model\{Cart, CartCode, CartItem, DeliverySpeed, Order, OrderItemStatus, OrderLineItem, OrderLineItemType, OrderStatus};
use Pantono\Cart\Orders;
use Pantono\Cart\Repository\ShoppingCartRepository;
use Pantono\Cart\ShoppingCart;
use Pantono\Cart\Event\CartAutomaticDiscountsEvent;
use Pantono\Customers\Customers;
use Pantono\Hydrator\Hydrator;
use Pantono\Locations\Model\{Country, Location};
use Pantono\Products\Model\{Discount, DiscountBase, DiscountCode, Product, ProductVatRate, ProductVersion};
use Pantono\Products\ProductDiscounts;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

class AutomaticDiscountsTest extends TestCase
{
    public function testMixedVatDiscountsAreGroupedAndConvertedToProductLinkedOrderLines(): void
    {
        $cart = $this->cart();
        $cart->setAutomaticDiscountProvider(fn(Cart $cart) => $this->discounts());

        self::assertSame([['name' => 'Member discount', 'amount' => 15.0]], $cart->getDiscountLineItems());
        self::assertEqualsWithDelta(15.0, $cart->getDiscount(), 0.000001);
        self::assertEqualsWithDelta(18.0, $cart->getVat(), 0.000001);
        self::assertEqualsWithDelta(203.0, $cart->getGrandTotal(), 0.000001);

        $order = $this->convert($cart);
        self::assertEqualsWithDelta(15.0, $order->getDiscountTotal(), 0.000001);
        self::assertEqualsWithDelta(18.0, $order->getVatTotal(), 0.000001);
        self::assertEqualsWithDelta(203.0, $order->getGrandTotal(), 0.000001);
        $lines = array_values(array_filter($order->getItems(), fn(OrderLineItem $line) => $line->getType()->isDiscount()));
        self::assertCount(2, $lines);
        foreach ([0 => [10.0, 0.2], 1 => [5.0, 0.0]] as $index => [$amount, $rate]) {
            self::assertSame('Member discount', $lines[$index]->getDescription());
            self::assertSame($cart->getItems()[$index]->getProduct()->getPublishedDraft(), $lines[$index]->getProductVersion());
            self::assertEqualsWithDelta(-$amount, $lines[$index]->getLineTotal(), 0.000001);
            self::assertEqualsWithDelta($rate, $lines[$index]->getVatRate()->getRate(), 0.000001);
        }
        self::assertEqualsWithDelta($order->getGrandTotal(), array_sum(array_map(fn(OrderLineItem $line) => $line->getLineTotalIncVat(), $order->getItems())), 0.000001);
    }

    public function testOrderDiscountDescriptionsStayWithTheirProducts(): void
    {
        $cart = $this->cart();
        $cart->setAutomaticDiscountProvider(fn(Cart $cart) => [
            ['cart_item_id' => 1, 'name' => 'Taxed member offer', 'amount_net' => 10.0],
            ['cart_item_id' => 2, 'name' => 'Zero-rate offer', 'amount_net' => 5.0],
        ]);
        $lines = array_values(array_filter($this->convert($cart)->getItems(), fn(OrderLineItem $line) => $line->getType()->isDiscount()));
        self::assertCount(2, $lines);
        self::assertSame('Taxed member offer', $lines[0]->getDescription());
        self::assertSame($cart->getItems()[0]->getProduct()->getPublishedDraft(), $lines[0]->getProductVersion());
        self::assertSame('Zero-rate offer', $lines[1]->getDescription());
        self::assertSame($cart->getItems()[1]->getProduct()->getPublishedDraft(), $lines[1]->getProductVersion());
    }

    public function testPercentageCodeAppliesAfterAutomaticDiscounts(): void
    {
        $cart = $this->cart();
        $cart->setAutomaticDiscountProvider(fn(Cart $cart) => $this->discounts());
        $cart->setCodes([$this->percentageCode()]);

        self::assertSame([
            ['name' => 'Member discount', 'amount' => 15.0],
            ['name' => 'Test discount', 'amount' => 18.5],
        ], $cart->getDiscountLineItems());
        self::assertEqualsWithDelta(33.5, $cart->getDiscount(), 0.000001);
        self::assertEqualsWithDelta(16.2, $cart->getVat(), 0.000001);
        self::assertEqualsWithDelta(182.7, $cart->getGrandTotal(), 0.000001);
        $order = $this->convert($cart);
        self::assertEqualsWithDelta(33.5, $order->getDiscountTotal(), 0.000001);
        self::assertEqualsWithDelta(16.2, $order->getVatTotal(), 0.000001);
        self::assertEqualsWithDelta(182.7, $order->getGrandTotal(), 0.000001);
    }

    public function testSnapshotSurvivesProviderChangeAndRestoresOnEquivalentCart(): void
    {
        $cart = $this->cart();
        $cart->setAutomaticDiscountProvider(fn(Cart $cart) => $this->discounts());
        $cart->snapshotAutomaticDiscounts();
        $snapshot = $cart->getAutomaticDiscountSnapshot();
        self::assertIsString($snapshot);
        self::assertIsArray(json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR));
        $calls = 0;
        $changedProvider = function (Cart $cart) use (&$calls): array {
            $calls++;
            return [['cart_item_id' => 1, 'name' => 'Changed', 'amount_net' => 30.0]];
        };
        $cart->setAutomaticDiscountProvider($changedProvider);
        self::assertSame([['name' => 'Member discount', 'amount' => 15.0]], $cart->getDiscountLineItems());
        self::assertSame($snapshot, $cart->getAutomaticDiscountSnapshot());

        $restored = $this->cart();
        $restored->setAutomaticDiscountProvider($changedProvider);
        $restored->setAutomaticDiscountSnapshot($snapshot);
        self::assertSame([['name' => 'Member discount', 'amount' => 15.0]], $restored->getDiscountLineItems());
        self::assertEqualsWithDelta(203.0, $restored->getGrandTotal(), 0.000001);
        self::assertSame(0, $calls);

        $restored->setAutomaticDiscountSnapshot(null);
        self::assertSame([['name' => 'Changed', 'amount' => 30.0]], $restored->getDiscountLineItems());
        self::assertSame(1, $calls);
    }

    public function testQuantityChangeInvalidatesSnapshotAndRecalculates(): void
    {
        $cart = $this->cart();
        $calls = 0;
        $cart->setAutomaticDiscountProvider(function (Cart $cart) use (&$calls): array {
            $calls++;
            return [['cart_item_id' => 1, 'name' => 'Quantity discount', 'amount_net' => 10.0 * $cart->getItems()[0]->getQuantity()]];
        });
        $cart->snapshotAutomaticDiscounts();
        self::assertNotNull($cart->getAutomaticDiscountSnapshot());
        $cart->getItems()[0]->setQuantity(2);
        self::assertNull($cart->getAutomaticDiscountSnapshot());
        self::assertSame([['name' => 'Quantity discount', 'amount' => 20.0]], $cart->getDiscountLineItems());
        self::assertSame(2, $calls);
    }

    public function testUserChangeInvalidatesSnapshotAndGuestCannotReceiveDiscounts(): void
    {
        $cart = $this->cart();
        $calls = 0;
        $cart->setAutomaticDiscountProvider(function (Cart $cart) use (&$calls): array {
            $calls++;
            return [['cart_item_id' => 1, 'name' => 'User discount', 'amount_net' => (float)$cart->getUser()->getId()]];
        });
        $cart->snapshotAutomaticDiscounts();
        $cart->setUser($this->user(2));
        self::assertNull($cart->getAutomaticDiscountSnapshot());
        self::assertSame([['name' => 'User discount', 'amount' => 2.0]], $cart->getDiscountLineItems());
        self::assertSame(2, $calls);
        $cart->snapshotAutomaticDiscounts();
        $cart->setUser(null);
        self::assertNull($cart->getAutomaticDiscountSnapshot());
        self::assertSame([], $cart->getDiscountLineItems());
        self::assertEqualsWithDelta(220.0, $cart->getGrandTotal(), 0.000001);
        self::assertSame(2, $calls);
    }

    public function testAutomaticDiscountsAreCappedPerItem(): void
    {
        $cart = $this->cart();
        $cart->setAutomaticDiscountProvider(fn(Cart $cart) => [
            ['cart_item_id' => 1, 'name' => 'First', 'amount_net' => 80.0],
            ['cart_item_id' => 1, 'name' => 'Second', 'amount_net' => 50.0],
            ['cart_item_id' => 2, 'name' => 'Third', 'amount_net' => 150.0],
        ]);
        self::assertSame([
            ['name' => 'First', 'amount' => 80.0],
            ['name' => 'Second', 'amount' => 20.0],
            ['name' => 'Third', 'amount' => 100.0],
        ], $cart->getDiscountLineItems());
        self::assertEqualsWithDelta(200.0, $cart->getDiscount(), 0.000001);
        self::assertEqualsWithDelta(0.0, $cart->getVat(), 0.000001);
        self::assertEqualsWithDelta(0.0, $cart->getGrandTotal(), 0.000001);
        self::assertEqualsWithDelta(0.0, $this->convert($cart)->getGrandTotal(), 0.000001);
    }

    public function testNoProviderLeavesTotalsUnchanged(): void
    {
        $cart = $this->cart();
        self::assertSame([], $cart->getDiscountLineItems());
        self::assertEqualsWithDelta(0.0, $cart->getDiscount(), 0.000001);
        self::assertEqualsWithDelta(20.0, $cart->getVat(), 0.000001);
        self::assertEqualsWithDelta(220.0, $cart->getGrandTotal(), 0.000001);
    }

    public function testProviderResultsAreCachedUntilCartOrProviderChanges(): void
    {
        $cart = $this->cart();
        $calls = 0;
        $cart->setAutomaticDiscountProvider(function (Cart $received) use ($cart, &$calls): array {
            self::assertSame($cart, $received);
            $calls++;
            return $this->discounts();
        });
        $cart->getDiscountLineItems();
        $cart->getDiscount();
        $cart->getVat();
        $cart->getGrandTotal();
        self::assertSame(1, $calls);
        $cart->getItems()[0]->setQuantity(2);
        $cart->getGrandTotal();
        $cart->getDiscount();
        self::assertSame(2, $calls);
        $cart->setAutomaticDiscountProvider(function (Cart $received) use (&$calls): array {
            $calls++;
            return [];
        });
        self::assertSame([], $cart->getDiscountLineItems());
        self::assertSame(3, $calls);
    }

    public function testServiceDispatchesEventForLoadedCart(): void
    {
        $cart = $this->cart();
        $hydrator = $this->createStub(Hydrator::class);
        $hydrator->method('lookupRecord')->willReturn($cart);
        $dispatcher = new EventDispatcher();
        $calls = 0;
        $dispatcher->addListener(CartAutomaticDiscountsEvent::class, function (CartAutomaticDiscountsEvent $event) use (&$calls, $cart) {
            self::assertSame($cart, $event->getCart());
            $calls++;
            $event->addDiscount(1, 'Member discount', 10);
            $event->addDiscount(2, 'Member discount', 5);
        });
        $service = new ShoppingCart($this->createStub(ShoppingCartRepository::class), $hydrator, $dispatcher, $this->createStub(Customers::class), $this->createStub(ProductDiscounts::class));
        $loaded = $service->getCartById(1);
        self::assertSame(15.0, $loaded->getDiscount());
        self::assertSame(203.0, $loaded->getGrandTotal());
        self::assertSame(1, $calls);
    }

    private function discounts(): array
    {
        return [
            ['cart_item_id' => 1, 'name' => 'Member discount', 'amount_net' => 10.0],
            ['cart_item_id' => 2, 'name' => 'Member discount', 'amount_net' => 5.0],
        ];
    }

    private function user(int $id): User
    {
        $user = new User();
        $user->setId($id);
        return $user;
    }

    private function cart(): Cart
    {
        $cart = new Cart();
        $cart->setUser($this->user(1));
        $cart->setForename('Test');
        $cart->setSurname('Customer');
        $cart->setTelephone('01234567890');
        $cart->setEmail('test@example.com');
        $country = new Country();
        $country->setId(1);
        $location = new Location();
        $location->setCountry($country);
        $cart->setShippingLocation($location);
        $cart->setBillingLocation($location);
        $speed = new DeliverySpeed();
        $speed->setId(1);
        $cart->setDeliverySpeed($speed);
        $items = [];
        foreach ([1 => 0.2, 2 => 0.0] as $id => $rate) {
            $version = new ProductVersion();
            $version->setPrice(100);
            $version->setVatRate($this->vatRate($rate));
            $version->setWeight(1);
            $version->setDeliveryPrice(null);
            $product = new Product();
            $product->setId($id);
            $product->setPublishedDraft($version);
            $item = new CartItem();
            $item->setId($id);
            $item->setProduct($product);
            $item->setQuantity(1);
            $items[] = $item;
        }
        $cart->setItems($items);
        return $cart;
    }

    private function percentageCode(): CartCode
    {
        $base = new DiscountBase();
        $base->setPercentage(true);
        $base->setAmount(false);
        $base->setFreeDelivery(false);
        $discount = new Discount();
        $discount->setBase($base);
        $discount->setName('Test discount');
        $discount->setAmount(10);
        $code = new DiscountCode();
        $code->setCode('TEST');
        $code->setDiscount($discount);
        $cartCode = new CartCode();
        $cartCode->setCode($code);
        return $cartCode;
    }

    private function vatRate(float $rate): ProductVatRate
    {
        $vat = new ProductVatRate();
        $vat->setId((int)($rate * 100) + 1);
        $vat->setRate($rate);
        return $vat;
    }

    private function lineType(int $id): OrderLineItemType
    {
        $type = new OrderLineItemType();
        $type->setId($id);
        $type->setProduct($id === Orders::LINE_TYPE_PRODUCT);
        $type->setDelivery($id === Orders::LINE_TYPE_DELIVERY);
        $type->setDiscount($id === Orders::LINE_TYPE_DISCOUNT);
        return $type;
    }

    private function convert(Cart $cart): Order
    {
        $hydrator = $this->createStub(Hydrator::class);
        $hydrator->method('lookupRecord')->willReturnCallback(fn(string $class, int $id) => match ($class) {
            OrderStatus::class => new OrderStatus(),
            OrderItemStatus::class => new OrderItemStatus(),
            OrderLineItemType::class => $this->lineType($id),
        });
        $service = new ShoppingCart(
            $this->createStub(ShoppingCartRepository::class),
            $hydrator,
            new EventDispatcher(),
            $this->createStub(Customers::class),
            $this->createStub(ProductDiscounts::class)
        );
        return $service->convertCartToOrder($cart);
    }
}
