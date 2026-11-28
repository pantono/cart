<?php

namespace Pantono\Cart\Event;

use Pantono\Cart\Model\Order;
use Pantono\Cart\Model\OrderLineItem;
use Symfony\Contracts\EventDispatcher\Event;

final class PostOrderItemsCancelledEvent extends Event
{
    /** @param OrderLineItem[] $items */
    public function __construct(private readonly Order $order, private readonly array $items, private readonly ?string $reason)
    {
    }

    public function getOrder(): Order
    {
        return $this->order;
    }

    /** @return OrderLineItem[] */
    public function getItems(): array
    {
        return $this->items;
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }
}