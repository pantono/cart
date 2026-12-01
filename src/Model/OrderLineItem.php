<?php

namespace Pantono\Cart\Model;

use Pantono\Contracts\Attributes\DatabaseTable;
use Pantono\Products\Model\ProductVersion;
use Pantono\Contracts\Attributes\Database\OneToOne;
use Pantono\Contracts\Attributes\FieldName;
use Pantono\Products\Model\ProductVatRate;
use Pantono\Contracts\Application\Interfaces\SavableInterface;
use Pantono\Database\Traits\SavableModel;
use Pantono\Customers\Model\Company;
use Pantono\Contracts\Attributes\EagerLoad;

#[DatabaseTable('order_line_item'), EagerLoad]
class OrderLineItem implements SavableInterface
{
    use SavableModel;

    private ?int $id = null;
    private int $orderId;
    #[OneToOne(targetModel: OrderLineItemType::class), FieldName('type_id')]
    private ?OrderLineItemType $type = null;
    #[OneToOne(targetModel: ProductVersion::class), FieldName('product_version_id')]
    private ?ProductVersion $productVersion = null;
    #[OneToOne(targetModel: OrderItemStatus::class), FieldName('status_id')]
    private ?OrderItemStatus $status = null;
    #[OneToOne(targetModel: ProductVatRate::class), FieldName('vat_rate_id')]
    private ?ProductVatRate $vatRate = null;
    private int $quantity;
    private float $price;
    private ?string $description = null;
    private ?\DateTimeInterface $estimatedDeliveryDate = null;
    private ?\DateTimeInterface $dateDispatched = null;
    private ?string $trackingNumber = null;
    private ?string $trackingType = null;
    #[OneToOne(targetModel: Company::class), FieldName('company_id')]
    private ?Company $company = null;
    private ?float $commissionRate = null;
    #[OneToOne(targetModel: DeliverySpeed::class), FieldName('delivery_speed_id')]
    private ?DeliverySpeed $deliverySpeed = null;
    private int $restockedQuantity = 0;
    #[FieldName('deducted_stock_quantity')]
    private int $stockDeductedQuantity = 0;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    public function getOrderId(): int
    {
        return $this->orderId;
    }

    public function setOrderId(int $orderId): void
    {
        $this->orderId = $orderId;
    }

    public function getType(): ?OrderLineItemType
    {
        return $this->type;
    }

    public function setType(?OrderLineItemType $type): void
    {
        $this->type = $type;
    }

    public function getProductVersion(): ?ProductVersion
    {
        return $this->productVersion;
    }

    public function setProductVersion(?ProductVersion $productVersion): void
    {
        $this->productVersion = $productVersion;
    }

    public function getStatus(): ?OrderItemStatus
    {
        return $this->status;
    }

    public function setStatus(?OrderItemStatus $status): void
    {
        $this->status = $status;
    }

    public function getVatRate(): ?ProductVatRate
    {
        return $this->vatRate;
    }

    public function setVatRate(?ProductVatRate $vatRate): void
    {
        $this->vatRate = $vatRate;
    }

    public function getQuantity(): int
    {
        return $this->quantity;
    }

    public function setQuantity(int $quantity): void
    {
        $this->quantity = $quantity;
    }

    public function getPrice(): float
    {
        return $this->price;
    }

    public function setPrice(float $price): void
    {
        $this->price = $price;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): void
    {
        $this->description = $description;
    }

    public function getEstimatedDeliveryDate(): ?\DateTimeInterface
    {
        return $this->estimatedDeliveryDate;
    }

    public function setEstimatedDeliveryDate(?\DateTimeInterface $estimatedDeliveryDate): void
    {
        $this->estimatedDeliveryDate = $estimatedDeliveryDate;
    }

    public function getDateDispatched(): ?\DateTimeInterface
    {
        return $this->dateDispatched;
    }

    public function setDateDispatched(?\DateTimeInterface $dateDispatched): void
    {
        $this->dateDispatched = $dateDispatched;
    }

    public function getTrackingNumber(): ?string
    {
        return $this->trackingNumber;
    }

    public function setTrackingNumber(?string $trackingNumber): void
    {
        $this->trackingNumber = $trackingNumber;
    }

    public function getTrackingType(): ?string
    {
        return $this->trackingType;
    }

    public function setTrackingType(?string $trackingType): void
    {
        $this->trackingType = $trackingType;
    }

    public function getCompany(): ?Company
    {
        return $this->company;
    }

    public function setCompany(?Company $company): void
    {
        $this->company = $company;
    }

    public function getLineTotal(): float
    {
        $price = $this->getType()?->isDiscount() ? -abs($this->getPrice()) : $this->getPrice();
        return $this->getQuantity() * $price;
    }

    public function getLineVatTotal(): float
    {
        return $this->getLineTotal() * ($this->getVatRate()?->getRate() ?? 0);
    }

    public function getItemPriceIncVat(): float
    {
        $price = $this->getType()?->isDiscount() ? -abs($this->getPrice()) : $this->getPrice();
        return $this->getVatRate()?->addToPrice($price) ?? $price;
    }

    public function getLineTotalIncVat(): float
    {
        return $this->getLineTotal() + $this->getLineVatTotal();
    }

    public function getCommissionRate(): ?float
    {
        return $this->commissionRate;
    }

    public function setCommissionRate(?float $commissionRate): void
    {
        $this->commissionRate = $commissionRate;
    }

    public function getDeliverySpeed(): ?DeliverySpeed
    {
        return $this->deliverySpeed;
    }

    public function setDeliverySpeed(?DeliverySpeed $speed): void
    {
        $this->deliverySpeed = $speed;
    }

    public function getRestockedQuantity(): int
    {
        return $this->restockedQuantity;
    }

    public function setRestockedQuantity(int $quantity): void
    {
        $this->restockedQuantity = $quantity;
    }

    public function getStockDeductedQuantity(): int
    {
        return $this->stockDeductedQuantity;
    }

    public function setStockDeductedQuantity(int $quantity): void
    {
        $this->stockDeductedQuantity = $quantity;
    }
}
