<?php

namespace Pantono\Cart\Tests;

use Pantono\Cart\Exception\NotEnoughStock;
use Pantono\Cart\Model\Cart;
use Pantono\Cart\ShoppingCart;
use Pantono\Contracts\Locator\LocatorInterface;
use Pantono\Hydrator\Locator\StaticLocator;
use Pantono\Products\Model\Product;
use PHPUnit\Framework\TestCase;

class CartStockAvailabilityTest extends TestCase
{
    private mixed $previousLocator;

    protected function setUp(): void
    {
        $property = new \ReflectionProperty(StaticLocator::class, 'locator');
        $this->previousLocator = $property->getValue();
        $property->setValue(null, null);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(StaticLocator::class, 'locator'))->setValue(null, $this->previousLocator);
    }

    public function testUsesAvailableStockForNewAndExistingItems(): void
    {
        $cart = new Cart();
        $cart->setId(1);
        $product = new Product();
        $product->setId(2);
        $product->setStockHolding(10);
        $service = $this->createMock(ShoppingCart::class);
        $service->expects(self::exactly(3))->method('getAvailableStock')->with($product, $cart)->willReturn(3);
        $locator = $this->createMock(LocatorInterface::class);
        $locator->method('getClassAutoWire')->with(ShoppingCart::class)->willReturn($service);
        StaticLocator::setLocator($locator);

        $item = $cart->addProduct($product, 2);
        self::assertSame($item, $cart->addProduct($product, 3));
        try {
            $cart->addProduct($product, 4);
            self::fail('Expected insufficient stock');
        } catch (NotEnoughStock $e) {
            self::assertSame(3, $item->getQuantity());
        }
    }

    public function testWithoutLocatorUsesRawStock(): void
    {
        $cart = new Cart();
        $product = new Product();
        $product->setId(2);
        $product->setStockHolding(2);
        $item = $cart->addProduct($product, 2);
        self::assertSame(2, $item->getQuantity());
        $this->expectException(NotEnoughStock::class);
        $cart->addProduct($product, 3);
    }

    public function testNewItemOverAvailableStockIsRejected(): void
    {
        $cart = new Cart();
        $product = new Product();
        $product->setId(2);
        $product->setStockHolding(10);
        $service = $this->createStub(ShoppingCart::class);
        $service->method('getAvailableStock')->willReturn(1);
        $locator = $this->createStub(LocatorInterface::class);
        $locator->method('getClassAutoWire')->willReturn($service);
        StaticLocator::setLocator($locator);
        try {
            $cart->addProduct($product, 2);
            self::fail('Expected insufficient stock');
        } catch (NotEnoughStock $e) {
            self::assertSame([], $cart->getItems());
        }
    }

    public function testUnsavedProductUsesRawStockWithLocator(): void
    {
        $locator = $this->createMock(LocatorInterface::class);
        $locator->expects(self::never())->method('getClassAutoWire');
        StaticLocator::setLocator($locator);
        $product = new Product();
        $product->setStockHolding(2);
        self::assertSame(2, (new Cart())->addProduct($product, 2)->getQuantity());
    }

    public function testLocatorFailureIsNotSilentlyIgnored(): void
    {
        $locator = $this->createStub(LocatorInterface::class);
        $locator->method('getClassAutoWire')->willThrowException(new \RuntimeException('Service unavailable'));
        StaticLocator::setLocator($locator);
        $product = new Product();
        $product->setId(2);
        $this->expectExceptionMessage('Service unavailable');
        (new Cart())->addProduct($product, 1);
    }
}