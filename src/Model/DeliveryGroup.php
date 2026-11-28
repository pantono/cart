<?php

namespace Pantono\Cart\Model;

use Pantono\Customers\Model\Company;
use Pantono\Products\Model\ProductVatRate;

final class DeliveryGroup
{
    /**
     * @param CartItem[] $items
     * @param DeliverySpeed[] $availableSpeeds
     */
    public function __construct(
        private readonly ?int $companyId,
        private readonly ?Company $company,
        private readonly array $items,
        private readonly array $availableSpeeds = [],
        private readonly ?DeliverySpeed $selectedSpeed = null,
        private readonly ?DeliveryCost $deliveryCost = null,
        private readonly bool $fixedPricePerUnit = false,
    ) {
    }

    public function getKey(): string
    {
        return $this->companyId === null ? 'default' : 'company:' . $this->companyId;
    }

    public function getCompanyId(): ?int
    {
        return $this->companyId;
    }

    public function getCompany(): ?Company
    {
        return $this->company;
    }

    /** @return CartItem[] */
    public function getItems(): array
    {
        return $this->items;
    }

    public function getWeight(): float
    {
        $weight = 0.0;
        foreach ($this->items as $item) {
            $version = $item->getProduct()->getPublishedDraft();
            if ($version !== null && $version->getDeliveryPrice() === null) {
                $weight += $version->getWeight() * $item->getQuantity();
            }
        }
        return $weight;
    }

    public function needsSpeed(): bool
    {
        foreach ($this->items as $item) {
            $version = $item->getProduct()->getPublishedDraft();
            if ($version === null || $version->getDeliveryPrice() === null) {
                return true;
            }
        }
        return false;
    }

    /** @return DeliverySpeed[] */
    public function getAvailableSpeeds(): array
    {
        return $this->availableSpeeds;
    }

    public function getSelectedSpeed(): ?DeliverySpeed
    {
        return $this->selectedSpeed;
    }

    public function getDeliveryCost(): ?DeliveryCost
    {
        return $this->deliveryCost;
    }

    public function getFixedDeliveryNet(): float
    {
        $total = 0.0;
        foreach ($this->items as $item) {
            $price = $item->getProduct()->getPublishedDraft()?->getDeliveryPrice();
            if ($price !== null) {
                $total += $price * ($this->fixedPricePerUnit ? $item->getQuantity() : 1);
            }
        }
        return $total;
    }

    public function getCostNet(): float
    {
        return ($this->deliveryCost?->getCost() ?? 0.0) + $this->getFixedDeliveryNet();
    }

    /** @return array<int, array{amount: float, vat_rate: ?ProductVatRate}> */
    public function getDeliveryCharges(): array
    {
        $charges = [];
        if ($this->deliveryCost !== null) {
            $charges[] = ['amount' => $this->deliveryCost->getCost(), 'vat_rate' => $this->deliveryCost->getVatRate()];
        }
        foreach ($this->items as $item) {
            $version = $item->getProduct()->getPublishedDraft();
            if ($version !== null && $version->getDeliveryPrice() !== null) {
                $charges[] = [
                    'amount' => $version->getDeliveryPrice() * ($this->fixedPricePerUnit ? $item->getQuantity() : 1),
                    'vat_rate' => $version->getVatRate(),
                ];
            }
        }
        return $charges;
    }

    public function getCostPence(): int
    {
        $total = (int) round(($this->deliveryCost?->getCost() ?? 0.0) * 100);
        foreach ($this->items as $item) {
            $price = $item->getProduct()->getPublishedDraft()?->getDeliveryPrice();
            if ($price !== null) {
                $total += (int) round($price * ($this->fixedPricePerUnit ? $item->getQuantity() : 1) * 100);
            }
        }
        return $total;
    }

    public function getVatRate(): ?ProductVatRate
    {
        if ($this->deliveryCost !== null) {
            return $this->deliveryCost->getVatRate();
        }
        foreach ($this->items as $item) {
            $version = $item->getProduct()->getPublishedDraft();
            if ($version !== null && $version->getDeliveryPrice() !== null) {
                return $version->getVatRate();
            }
        }
        return null;
    }
}