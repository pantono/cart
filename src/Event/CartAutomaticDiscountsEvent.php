<?php

namespace Pantono\Cart\Event;

use Pantono\Cart\Model\Cart;
use Symfony\Contracts\EventDispatcher\Event;

final class CartAutomaticDiscountsEvent extends Event
{
    private array $discounts = [];

    public function __construct(private readonly Cart $cart)
    {
    }

    public function getCart(): Cart
    {
        return $this->cart;
    }

    public function addDiscount(int $cartItemId, string $name, float $amountNet): void
    {
        $this->discounts[] = ['cart_item_id' => $cartItemId, 'name' => $name, 'amount_net' => $amountNet];
    }

    public function getDiscounts(): array
    {
        return $this->discounts;
    }
}