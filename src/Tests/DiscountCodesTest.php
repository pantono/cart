<?php

namespace Pantono\Cart\Tests;

use Pantono\Cart\Model\Cart;
use Pantono\Cart\Model\CartCode;
use Pantono\Cart\Model\CartItem;
use Pantono\Cart\Repository\ShoppingCartRepository;
use Pantono\Cart\ShoppingCart;
use Pantono\Customers\Customers;
use Pantono\Hydrator\Hydrator;
use Pantono\Products\Exception\DiscountCodeInvalidException;
use Pantono\Products\Model\Discount;
use Pantono\Products\Model\DiscountCode;
use Pantono\Products\Model\Product;
use Pantono\Products\Model\ProductVersion;
use Pantono\Products\ProductDiscounts;
use Pantono\Products\Products;
use Pantono\Products\Repository\DiscountsRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

class DiscountCodesTest extends TestCase
{
    public function testRealValidatorRejectsExpiredCode(): void
    {
        $code = $this->code(1);
        $code->getDiscount()->setLive(true);
        $code->setStartDate(new \DateTimeImmutable('2000-01-01'));
        $code->setEndDate(new \DateTimeImmutable('2001-01-01'));
        $discounts = new ProductDiscounts($this->createStub(DiscountsRepository::class), $this->createStub(Hydrator::class), new EventDispatcher(), $this->createStub(Products::class));
        try {
            $this->cart()->addCode($code, $discounts, null);
            self::fail('Expected expired code to be rejected');
        } catch (DiscountCodeInvalidException $exception) {
            self::assertSame('expired', $exception->getReason());
            self::assertSame('This code expired on 01/01/2001.', $exception->getMessage());
        }
    }
    public function testAddCodePropagatesValidationReasonAndPassesCustomerAndNetPence(): void
    {
        $cart = $this->cart();
        $code = $this->code(1);
        $discounts = $this->createMock(ProductDiscounts::class);
        $discounts->expects(self::once())->method('validateCode')->with($code, 42, 2599)
            ->willThrowException(new DiscountCodeInvalidException('expired', 'This code expired on 01/01/2020.'));
        try {
            $cart->addCode($code, $discounts, 42);
            self::fail('Expected validation to fail');
        } catch (DiscountCodeInvalidException $exception) {
            self::assertSame('expired', $exception->getReason());
            self::assertSame('This code expired on 01/01/2020.', $exception->getMessage());
            self::assertSame([], $cart->getCodes());
        }
    }

    public function testDuplicateDiscountIsANoop(): void
    {
        $cart = $this->cart();
        $code = $this->code(1);
        $cartCode = new CartCode();
        $cartCode->setCode($code);
        $cart->setCodes([$cartCode]);
        $discounts = $this->createMock(ProductDiscounts::class);
        $discounts->expects(self::never())->method('validateCode');
        self::assertTrue($cart->addCode($code, $discounts, null));
        self::assertCount(1, $cart->getCodes());
    }

    public function testValidationReloadsAndRemovesInvalidCodesAndSavesOnce(): void
    {
        $cart = $this->cart();
        $old = $this->code(1);
        $current = $this->code(1);
        $valid = $this->code(2);
        $cartCode = new CartCode();
        $cartCode->setCode($old);
        $validCartCode = new CartCode();
        $validCartCode->setCode($valid);
        $cart->setCodes([$cartCode, $validCartCode]);
        $discounts = $this->createMock(ProductDiscounts::class);
        $discounts->method('getDiscountCodeById')->willReturnCallback(fn(int $id) => $id === 1 ? $current : $valid);
        $discounts->expects(self::exactly(2))->method('validateCode')->willReturnCallback(function ($code, $customerId, $net) use ($current) {
            self::assertSame(42, $customerId);
            self::assertSame(2599, $net);
            if ($code === $current) {
                throw new DiscountCodeInvalidException('expired', 'Expired');
            }
        });
        $repository = $this->createMock(ShoppingCartRepository::class);
        $repository->expects(self::once())->method('saveCart')->with($cart);
        $service = new ShoppingCart($repository, $this->createStub(Hydrator::class), new EventDispatcher(), $this->createStub(Customers::class), $discounts);
        self::assertSame([['code' => $old, 'reason' => 'expired', 'message' => 'Expired']], $service->validateCodes($cart, 42));
        self::assertSame([$validCartCode], $cart->getCodes());
    }

    private function code(int $id): DiscountCode
    {
        $discount = new Discount();
        $discount->setId($id);
        $code = new DiscountCode();
        $code->setId($id);
        $code->setDiscount($discount);
        return $code;
    }

    private function cart(): Cart
    {
        $version = new ProductVersion();
        $version->setPrice(25.99);
        $product = new Product();
        $product->setPublishedDraft($version);
        $item = new CartItem();
        $item->setProduct($product);
        $item->setQuantity(1);
        $cart = new Cart();
        $cart->setItems([$item]);
        return $cart;
    }
}