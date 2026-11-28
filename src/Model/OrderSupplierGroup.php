<?php

namespace Pantono\Cart\Model;

use Pantono\Customers\Model\Company;

final class OrderSupplierGroup
{
    /** @param OrderLineItem[] $items @param OrderLineItem[] $deliveryLines */
    public function __construct(private readonly ?int $companyId, private readonly array $items, private readonly array $deliveryLines)
    {
    }

    public function getCompanyId(): ?int
    {
        return $this->companyId;
    }

    public function getCompany(): ?Company
    {
        foreach (array_merge($this->items, $this->deliveryLines) as $line) {
            if ($line->getCompany()?->getId() === $this->companyId && $line->getCompany() !== null) {
                return $line->getCompany();
            }
        }
        return null;
    }

    /** @return OrderLineItem[] */
    public function getItems(): array
    {
        return $this->items;
    }

    /** @return OrderLineItem[] */
    public function getActiveItems(): array
    {
        return array_values(array_filter($this->items, fn(OrderLineItem $line) => !$line->getStatus()?->isCancelled()));
    }

    /** @return OrderLineItem[] */
    public function getDeliveryLines(): array
    {
        return $this->deliveryLines;
    }

    public function getSubtotalPence(): int
    {
        return array_sum(array_map(fn(OrderLineItem $line) => (int)round($line->getLineTotal() * 100), $this->getActiveItems()));
    }

    public function getVatPence(): int
    {
        return array_sum(array_map(fn(OrderLineItem $line) => (int)round($line->getLineVatTotal() * 100), array_merge($this->getActiveItems(), $this->deliveryLines)));
    }

    public function getDeliveryPence(): int
    {
        return array_sum(array_map(fn(OrderLineItem $line) => (int)round($line->getLineTotal() * 100), $this->deliveryLines));
    }

    public function getCommissionPence(): int
    {
        return array_sum(array_map(fn(OrderLineItem $line) => (int)round((int)round($line->getLineTotal() * 100) * ($line->getCommissionRate() ?? 0) / 100), $this->getActiveItems()));
    }

    public function getStatus(): OrderSupplierGroupStatus
    {
        $active = $this->getActiveItems();
        if (!$active) {
            return OrderSupplierGroupStatus::Cancelled;
        }
        $dispatched = count(array_filter($active, fn(OrderLineItem $line) => $line->getStatus()?->isDispatched()));
        return match (true) {
            $dispatched === count($active) => OrderSupplierGroupStatus::Dispatched,
            $dispatched > 0 => OrderSupplierGroupStatus::PartiallyDispatched,
            default => OrderSupplierGroupStatus::Pending,
        };
    }

    public function getDispatchedAt(): ?\DateTimeInterface
    {
        if ($this->getStatus() !== OrderSupplierGroupStatus::Dispatched) {
            return null;
        }
        $latest = null;
        foreach ($this->getActiveItems() as $line) {
            $date = $line->getDateDispatched();
            if ($date !== null && ($latest === null || $date > $latest)) {
                $latest = $date;
            }
        }
        return $latest;
    }

    /** @return array<array{carrier: ?string, number: ?string}> */
    public function getTracking(): array
    {
        $tracking = [];
        foreach (array_merge($this->items, $this->deliveryLines) as $line) {
            $pair = ['carrier' => $line->getTrackingType(), 'number' => $line->getTrackingNumber()];
            if (($pair['carrier'] !== null || $pair['number'] !== null) && !in_array($pair, $tracking, true)) {
                $tracking[] = $pair;
            }
        }
        return $tracking;
    }
}
