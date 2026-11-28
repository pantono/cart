<?php

namespace Pantono\Cart\Event;

use Pantono\Cart\Model\Cart;
use Pantono\Cart\Model\CartItem;
use Pantono\Cart\Model\OrderLineItem;
use Symfony\Contracts\EventDispatcher\Event;

final class ResolveLineCommissionEvent extends Event
{
    private ?float $commissionRate = null;

    public function __construct(
        private readonly Cart $cart,
        private readonly CartItem $cartItem,
        private readonly OrderLineItem $line,
        ?float $commissionRate = null
    ) {
        $this->setCommissionRate($commissionRate);
    }

    public function getCart(): Cart
    {
        return $this->cart;
    }

    public function getCartItem(): CartItem
    {
        return $this->cartItem;
    }

    public function getLine(): OrderLineItem
    {
        return $this->line;
    }

    public function getCommissionRate(): ?float
    {
        return $this->commissionRate;
    }

    public function setCommissionRate(?float $rate): void
    {
        if ($rate !== null && (!is_finite($rate) || $rate < 0 || $rate > 100)) {
            throw new \InvalidArgumentException('Commission rate must be between 0 and 100');
        }
        $this->commissionRate = $rate;
    }
}