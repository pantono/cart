<?php

namespace Pantono\Cart\Event;

use Pantono\Cart\Model\Cart;
use Pantono\Cart\Model\CartItem;
use Symfony\Contracts\EventDispatcher\Event;

final class ResolveDeliveryGroupEvent extends Event
{
    public function __construct(private readonly Cart $cart, private readonly CartItem $item, private ?int $companyId)
    {
    }

    public function getCart(): Cart
    {
        return $this->cart;
    }

    public function getItem(): CartItem
    {
        return $this->item;
    }

    public function getCompanyId(): ?int
    {
        return $this->companyId;
    }

    public function setCompanyId(?int $companyId): void
    {
        $this->companyId = $companyId;
    }
}