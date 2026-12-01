<?php

namespace Pantono\Cart\Event;

use Pantono\Cart\Model\Cart;
use Symfony\Contracts\EventDispatcher\Event;

final class CartAutomaticDiscountsEvent extends Event
{
    /** @var array<int, array{cart_item_id: int, name: string, amount_net: float}> */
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

    /** @return array<int, array{cart_item_id: int, name: string, amount_net: float}> */
    public function getDiscounts(): array
    {
        return $this->discounts;
    }
}