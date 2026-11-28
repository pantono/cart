<?php

namespace Pantono\Cart\Tests;

use Pantono\Cart\Model\Cart;
use Pantono\Cart\Model\CartCode;
use Pantono\Cart\Model\CartItem;
use Pantono\Cart\Model\DeliveryCost;
use Pantono\Cart\Model\DeliveryGroup;
use Pantono\Products\Model\Discount;
use Pantono\Products\Model\DiscountBase;
use Pantono\Products\Model\DiscountCode;
use Pantono\Products\Model\Product;
use Pantono\Products\Model\ProductVatRate;
use Pantono\Products\Model\ProductVersion;
use PHPUnit\Framework\TestCase;

class CartDeliveryTotalsTest extends TestCase
{
    private function item(float $weight, int $quantity, ?float $delivery, float $rate): CartItem
    {
        $vat = new ProductVatRate();
        $vat->setRate($rate);
        $version = new ProductVersion();
        $version->setPrice(10);
        $version->setWeight($weight);
        $version->setDeliveryPrice($delivery);
        $version->setVatRate($vat);
        $product = new Product();
        $product->setPublishedDraft($version);
        $item = new CartItem();
        $item->setProduct($product);
        $item->setQuantity($quantity);
        return $item;
    }

    public function testQuantityWeightAndFixedDeliveryFallback(): void
    {
        $cart = new Cart();
        $cart->setItems([$this->item(2, 3, null, 0.2), $this->item(5, 2, 4, 0.05)]);
        self::assertSame(16.0, $cart->getTotalWeight());
        self::assertSame(6.0, $cart->getWeightsWithoutCosts());
        self::assertSame(4.0, $cart->getShippingCostNet());
        self::assertEqualsWithDelta(4.2, $cart->getShippingCostGross(), 0.00001);
        self::assertSame(7.2, $cart->getVat());
        self::assertSame(61.2, $cart->getGrandTotal());
        self::assertSame(6120, $cart->getGrandTotalPence());
    }

    public function testFixedOnlyNeedsNoSpeedAndFreeDeliveryRemovesItsVat(): void
    {
        $cart = new Cart();
        $cart->setItems([$this->item(1, 2, 4, 0.2)]);
        $base = new DiscountBase();
        $base->setFreeDelivery(true);
        $base->setPercentage(false);
        $base->setAmount(false);
        $discount = new Discount();
        $discount->setBase($base);
        $code = new DiscountCode();
        $code->setCode('FREE');
        $code->setDiscount($discount);
        $cartCode = new CartCode();
        $cartCode->setCode($code);
        $cart->setCodes([$cartCode]);
        self::assertSame(4.0, $cart->getDiscount());
        self::assertSame(4.0, $cart->getVat());
        self::assertSame(24.0, $cart->getGrandTotal());
        self::assertNotContains('delivery_speed', array_column($cart->getValidationErrors(), 'field'));
    }

    public function testGroupTotalsAndFreeDeliveryUseEachGroupVat(): void
    {
        $first = $this->item(1, 1, null, 0.2);
        $second = $this->item(1, 1, 4, 0.05);
        $vat = new ProductVatRate();
        $vat->setRate(0.2);
        $cost = new DeliveryCost();
        $cost->setCost(10);
        $cost->setVatRate($vat);
        $cart = new Cart();
        $cart->setItems([$first, $second]);
        $cart->setDeliveryGroups([
            new DeliveryGroup(null, null, [$first], deliveryCost: $cost),
            new DeliveryGroup(42, null, [$second]),
        ]);
        self::assertSame(14.0, $cart->getShippingCostNet());
        self::assertEqualsWithDelta(16.2, $cart->getShippingCostGross(), 0.00001);
        self::assertSame(4.7, $cart->getVat());
        self::assertSame(3870, $cart->getGrandTotalPence());
        $fields = array_column($cart->getValidationErrors(), 'field');
        self::assertContains('delivery_speed', $fields);
        self::assertNotContains('delivery_speed:42', $fields);

        $base = new DiscountBase();
        $base->setFreeDelivery(true);
        $base->setPercentage(false);
        $base->setAmount(false);
        $discount = new Discount();
        $discount->setBase($base);
        $code = new DiscountCode();
        $code->setCode('FREE');
        $code->setDiscount($discount);
        $cartCode = new CartCode();
        $cartCode->setCode($code);
        $cart->setCodes([$cartCode]);
        self::assertSame(14.0, $cart->getDiscount());
        self::assertSame(2.5, $cart->getVat());
        self::assertSame(22.5, $cart->getGrandTotal());
        self::assertCount(2, $cart->getDiscountVatBreakdown());
    }

    public function testNonDefaultGroupRequiresItsOwnSpeedEvenAtZeroWeight(): void
    {
        $item = $this->item(0, 1, null, 0.2);
        $cart = new Cart();
        $cart->setItems([$item]);
        $cart->setDeliveryGroups([new DeliveryGroup(42, null, [$item])]);
        self::assertContains('delivery_speed:42', array_column($cart->getValidationErrors(), 'field'));
    }

    public function testMixedFixedDeliveryRatesWithinOneGroup(): void
    {
        $standard = $this->item(1, 2, 4, 0.2);
        $reduced = $this->item(1, 3, 6, 0.05);
        $weighted = $this->item(1, 1, null, 0.2);
        $vat = new ProductVatRate();
        $vat->setRate(0.1);
        $cost = new DeliveryCost();
        $cost->setCost(10);
        $cost->setVatRate($vat);
        $group = new DeliveryGroup(null, null, [$standard, $reduced, $weighted], deliveryCost: $cost, fixedPricePerUnit: true);
        $cart = new Cart();
        $cart->setItems([$standard, $reduced, $weighted]);
        $cart->setDeliveryGroups([$group]);

        self::assertSame(36.0, $group->getCostNet());
        self::assertSame(36.0, $cart->getShippingCostNet());
        self::assertEqualsWithDelta(39.5, $cart->getShippingCostGross(), 0.00001);
        self::assertSame(11.0, $cart->getVat());
        self::assertSame(107.0, $cart->getGrandTotal());

        $base = new DiscountBase();
        $base->setFreeDelivery(true);
        $base->setPercentage(false);
        $base->setAmount(false);
        $discount = new Discount();
        $discount->setBase($base);
        $code = new DiscountCode();
        $code->setCode('FREE');
        $code->setDiscount($discount);
        $cartCode = new CartCode();
        $cartCode->setCode($code);
        $cart->setCodes([$cartCode]);
        self::assertSame(36.0, $cart->getDiscount());
        self::assertSame(7.5, $cart->getVat());
        self::assertSame(67.5, $cart->getGrandTotal());
        $breakdown = $cart->getDiscountVatBreakdown();
        self::assertCount(3, $breakdown);
        self::assertEquals([10, 8, 18], array_column($breakdown, 'amount'));
        self::assertEquals([0.1, 0.2, 0.05], array_map(fn($entry) => $entry['vat_rate']->getRate(), $breakdown));
    }

    public function testFixedOnlyGroupUsesEachRateAndChargesPerLineByDefault(): void
    {
        $standard = $this->item(1, 2, 4, 0.2);
        $zero = $this->item(1, 3, 6, 0);
        $group = new DeliveryGroup(null, null, [$standard, $zero]);
        $cart = new Cart();
        $cart->setItems([$standard, $zero]);
        $cart->setDeliveryGroups([$group]);

        self::assertSame(10.0, $group->getCostNet());
        self::assertSame(1000, $group->getCostPence());
        self::assertEqualsWithDelta(10.8, $cart->getShippingCostGross(), 0.00001);
        self::assertSame(4.8, $cart->getVat());
        self::assertSame(64.8, $cart->getGrandTotal());
    }
}