<?php

namespace Pantono\Cart\Event;

use Pantono\Cart\Model\Order;
use Pantono\Cart\Model\OrderLineItem;
use Symfony\Contracts\EventDispatcher\Event;

final class PostOrderItemsDispatchedEvent extends Event
{
    /** @param OrderLineItem[] $items */
    public function __construct(private readonly Order $order, private readonly ?int $companyId, private readonly array $items, private readonly string $carrier, private readonly string $trackingNumber)
    {
    }

    public function getOrder(): Order
    {
        return $this->order;
    }

    public function getCompanyId(): ?int
    {
        return $this->companyId;
    }

    /** @return OrderLineItem[] */
    public function getItems(): array
    {
        return $this->items;
    }

    public function getCarrier(): string
    {
        return $this->carrier;
    }

    public function getTrackingNumber(): string
    {
        return $this->trackingNumber;
    }
}
