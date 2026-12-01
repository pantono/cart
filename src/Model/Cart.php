<?php

namespace Pantono\Cart\Model;

use Pantono\Contracts\Attributes\DatabaseTable;
use Pantono\Authentication\Model\User;
use Pantono\Contracts\Attributes\Database\OneToOne;
use Pantono\Contracts\Attributes\Database\OneToMany;
use Pantono\Contracts\Application\Interfaces\SavableInterface;
use Pantono\Database\Traits\SavableModel;
use Pantono\Contracts\Attributes\Locator;
use Pantono\Cart\ShoppingCart;
use Pantono\Products\Model\DiscountCode;
use Pantono\Products\ProductDiscounts;
use Pantono\Payments\Model\Payment;
use Pantono\Products\Model\Product;
use Pantono\Products\Model\ProductVatRate;
use Pantono\Contracts\Attributes\FieldName;
use Pantono\Locations\Model\Location;
use Pantono\Cart\Exception\NotEnoughStock;
use Pantono\Contracts\Attributes\Lazy;
use Pantono\Container\StaticContainer;
use Pantono\Core\Helper\ConfigHelper;
use Pantono\Hydrator\Locator\StaticLocator;
use Pantono\Contracts\Attributes\NoSave;

#[DatabaseTable('cart')]
class Cart implements SavableInterface
{
    use SavableModel;

    private ?int $id = null;
    private string $sessionId;
    private \DateTimeInterface $dateCreated;
    private \DateTimeInterface $dateUpdated;
    #[OneToOne(targetModel: DeliverySpeed::class), FieldName('delivery_speed_id')]
    private ?DeliverySpeed $deliverySpeed = null;
    #[OneToOne(targetModel: User::class), FieldName('user_id')]
    private ?User $user = null;
    #[OneToOne(targetModel: Location::class), FieldName('shipping_location_id')]
    private ?Location $shippingLocation = null;
    #[OneToOne(targetModel: Location::class), FieldName('billing_location_id')]
    private ?Location $billingLocation = null;
    private ?string $forename = null;
    private ?string $surname = null;
    private ?string $email = null;
    private ?string $telephone = null;
    /**
     * @var CartItem[]
     */
    #[OneToMany(targetModel: CartItem::class, mappedBy: 'cart_id')]
    private array $items = [];
    /**
     * @var Payment[]
     */
    #[Locator(methodName: 'getPaymentsForCart', className: ShoppingCart::class), FieldName('$this')]
    private array $payments = [];
    /**
     * @var CartCode[]
     */
    #[Locator(methodName: 'getCodesForCart', className: ShoppingCart::class), FieldName('$this')]
    private array $codes = [];
    /**
     * @var DeliverySpeed[]
     */
    #[Locator(methodName: 'getAvailableSpeedsForCart', className: ShoppingCart::class), FieldName('$this'), Lazy]
    private array $availableSpeeds = [];
    /**
     * @var DeliveryGroup[]
     */
    #[Locator(methodName: 'getDeliveryGroups', className: ShoppingCart::class), FieldName('$this'), Lazy]
    private array $deliveryGroups = [];
    #[OneToOne(targetModel: Order::class), FieldName('order_id')]
    private ?Order $order = null;
    /**
     * @var CartStockReservation[]
     */
    #[OneToMany(targetModel: CartStockReservation::class, mappedBy: 'cart_id')]
    private array $stockReservations = [];
    private ?string $automaticDiscountSnapshot = null;
    /** @var null|\Closure(Cart): array<int, array{cart_item_id: int, name: string, amount_net: float}> */
    #[NoSave]
    private ?\Closure $automaticDiscountProvider = null;
    /** @var null|\Closure(Cart): array<int, array{cart_item_id: int, name: string, amount_net: float}> */
    #[NoSave]
    private ?\Closure $defaultAutomaticDiscountProvider = null;
    /** @var null|array<int, array{cart_item_id: int, name: string, amount_net: float}> */
    #[NoSave]
    private ?array $automaticDiscountCache = null;
    #[NoSave]
    private ?string $automaticDiscountCacheKey = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    public function getSessionId(): string
    {
        return $this->sessionId;
    }

    public function setSessionId(string $sessionId): void
    {
        $this->sessionId = $sessionId;
    }

    public function getDateCreated(): \DateTimeInterface
    {
        return $this->dateCreated;
    }

    public function setDateCreated(\DateTimeInterface $dateCreated): void
    {
        $this->dateCreated = $dateCreated;
    }

    public function getDateUpdated(): \DateTimeInterface
    {
        return $this->dateUpdated;
    }

    public function setDateUpdated(\DateTimeInterface $dateUpdated): void
    {
        $this->dateUpdated = $dateUpdated;
    }

    public function getDeliverySpeed(): ?DeliverySpeed
    {
        return $this->deliverySpeed;
    }

    public function setDeliverySpeed(?DeliverySpeed $deliverySpeed): void
    {
        $this->deliverySpeed = $deliverySpeed;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): void
    {
        $this->user = $user;
    }

    public function getShippingLocation(): ?Location
    {
        return $this->shippingLocation;
    }

    public function setShippingLocation(?Location $shippingLocation): void
    {
        $this->shippingLocation = $shippingLocation;
    }

    public function getBillingLocation(): ?Location
    {
        return $this->billingLocation;
    }

    public function setBillingLocation(?Location $billingLocation): void
    {
        $this->billingLocation = $billingLocation;
    }

    public function getForename(): ?string
    {
        return $this->forename;
    }

    public function setForename(?string $forename): void
    {
        $this->forename = $forename;
    }

    public function getSurname(): ?string
    {
        return $this->surname;
    }

    public function setSurname(?string $surname): void
    {
        $this->surname = $surname;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): void
    {
        $this->email = $email;
    }

    public function getTelephone(): ?string
    {
        return $this->telephone;
    }

    public function setTelephone(?string $telephone): void
    {
        $this->telephone = $telephone;
    }

    /**
     * @return CartItem[]
     */
    public function getItems(): array
    {
        return $this->items;
    }

    public function setItems(array $items): void
    {
        $this->items = $items;
    }

    /**
     * @return Payment[]
     */
    public function getPayments(): array
    {
        return $this->payments;
    }

    public function setPayments(array $payments): void
    {
        $this->payments = $payments;
    }

    public function addPayment(Payment $payment): void
    {
        $this->snapshotAutomaticDiscounts();
        $this->payments[] = $payment;
    }

    /** @param null|callable(Cart): array<int, array{cart_item_id: int, name: string, amount_net: float}> $provider */
    public function setAutomaticDiscountProvider(?callable $provider): void
    {
        $this->automaticDiscountProvider = $provider === null ? null : \Closure::fromCallable($provider);
        $this->automaticDiscountCache = null;
    }

    /** @param callable(Cart): array<int, array{cart_item_id: int, name: string, amount_net: float}> $provider */
    public function setDefaultAutomaticDiscountProvider(callable $provider): void
    {
        if ($this->defaultAutomaticDiscountProvider === null) {
            $this->defaultAutomaticDiscountProvider = \Closure::fromCallable($provider);
            $this->automaticDiscountCache = null;
        }
    }

    public function getAutomaticDiscountSnapshot(): ?string
    {
        if ($this->automaticDiscountSnapshot !== null) {
            $snapshot = json_decode($this->automaticDiscountSnapshot, true, 512, JSON_THROW_ON_ERROR);
            if (($snapshot['key'] ?? null) !== $this->automaticDiscountKey()) {
                $this->automaticDiscountSnapshot = null;
            }
        }
        return $this->automaticDiscountSnapshot;
    }

    public function setAutomaticDiscountSnapshot(?string $snapshot): void
    {
        $this->automaticDiscountSnapshot = $snapshot;
        $this->automaticDiscountCache = null;
    }

    public function snapshotAutomaticDiscounts(): void
    {
        foreach ($this->getItems() as $item) {
            if ($item->getId() === null) {
                throw new \LogicException('Cart items must be saved before snapshotting discounts');
            }
        }
        $this->automaticDiscountSnapshot = json_encode([
            'key' => $this->automaticDiscountKey(),
            'discounts' => $this->getAutomaticDiscounts(),
        ], JSON_THROW_ON_ERROR);
    }

    private function automaticDiscountKey(): string
    {
        $items = [];
        foreach ($this->getItems() as $item) {
            $version = $item->getProduct()->getPublishedDraft();
            $items[] = [$item->getId(), $item->getProduct()->getId(), $item->getQuantity(), $version->getPrice()];
        }
        usort($items, static fn(array $a, array $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $user = $this->getUser();
        $userKey = $user === null ? null : ($user->getId() ?? 'object:' . spl_object_id($user));
        return hash('sha256', json_encode([$userKey, $items], JSON_THROW_ON_ERROR));
    }

    /** @return array<int, array{cart_item_id: int, name: string, amount_net: float}> */
    public function getAutomaticDiscounts(): array
    {
        $key = $this->automaticDiscountKey();
        $snapshot = $this->getAutomaticDiscountSnapshot();
        if ($snapshot !== null) {
            return json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR)['discounts'];
        }
        if ($this->automaticDiscountCache !== null && $this->automaticDiscountCacheKey === $key) {
            return $this->automaticDiscountCache;
        }
        $discounts = [];
        if ($this->getUser() !== null) {
            if ($this->automaticDiscountProvider !== null) {
                $discounts = ($this->automaticDiscountProvider)($this);
            } elseif ($this->defaultAutomaticDiscountProvider !== null) {
                $discounts = ($this->defaultAutomaticDiscountProvider)($this);
            } else {
                try {
                    $locator = StaticLocator::getLocator();
                } catch (\RuntimeException $e) {
                    $locator = null;
                }
                if ($locator !== null) {
                    $discounts = $locator->getClassAutoWire(ShoppingCart::class)->getAutomaticDiscountsForCart($this);
                }
            }
        }
        $items = [];
        foreach ($this->getItems() as $item) {
            if ($item->getId() !== null) {
                $items[$item->getId()] = max(0, round($item->getProduct()->getPublishedDraft()->getPrice() * $item->getQuantity(), 2));
            }
        }
        $result = [];
        foreach ($discounts as $discount) {
            $id = $discount['cart_item_id'];
            if (!isset($items[$id]) || !is_string($discount['name']) || !is_numeric($discount['amount_net']) || !is_finite((float)$discount['amount_net'])) {
                throw new \InvalidArgumentException('Invalid automatic discount');
            }
            $amount = min($items[$id], max(0, round((float)$discount['amount_net'], 2)));
            $items[$id] = round($items[$id] - $amount, 2);
            if ($amount > 0) {
                $result[] = ['cart_item_id' => $id, 'name' => $discount['name'], 'amount_net' => $amount];
            }
        }
        $this->automaticDiscountCacheKey = $key;
        return $this->automaticDiscountCache = $result;
    }

    /**
     * @return CartCode[]
     */
    public function getCodes(): array
    {
        return $this->codes;
    }

    public function setCodes(array $codes): void
    {
        $this->codes = $codes;
    }

    /**
     * @return DeliverySpeed[]
     */
    public function getAvailableSpeeds(): array
    {
        return $this->availableSpeeds;
    }

    public function setAvailableSpeeds(array $availableSpeeds): void
    {
        $this->availableSpeeds = $availableSpeeds;
    }

    /**
     * @return DeliveryGroup[]
     */
    public function getDeliveryGroups(): array
    {
        return $this->deliveryGroups;
    }

    /**
     * @param DeliveryGroup[] $deliveryGroups
     */
    public function setDeliveryGroups(array $deliveryGroups): void
    {
        $this->deliveryGroups = $deliveryGroups;
    }

    public function getOrder(): ?Order
    {
        return $this->order;
    }

    public function setOrder(?Order $order): void
    {
        $this->order = $order;
    }

    public function addCode(DiscountCode $code, ProductDiscounts $discounts, ?int $customerId = null): bool
    {
        foreach ($this->getCodes() as $cartCode) {
            if ($code->getDiscount() !== null && $code->getDiscount()->getId() !== null && $code->getDiscount()->getId() === $cartCode->getCode()?->getDiscount()?->getId()) {
                return true;
            }
        }
        $discounts->validateCode($code, $customerId, (int)round($this->getItemTotalNet() * 100));
        $codes = $this->getCodes();
        $cartCode = new CartCode();
        $cartCode->setCode($code);
        $cartCode->setDateAdded(new \DateTime);
        $codes[] = $cartCode;
        $this->setCodes($codes);
        return true;
    }

    public function addProduct(Product $product, int $quantity): CartItem
    {
        try {
            $locator = StaticLocator::getLocator();
        } catch (\RuntimeException $e) {
            $locator = null;
        }
        $availableStock = $locator === null || $product->getId() === null
            ? $product->getStockHolding()
            : $locator->getClassAutoWire(ShoppingCart::class)->getAvailableStock($product, $this);
        if ($quantity > $availableStock) {
            throw new NotEnoughStock('Not enough stock to add ' . $quantity . ' to cart');
        }
        foreach ($this->getItems() as $item) {
            if ($item->getProduct()->getId() === $product->getId()) {
                $item->setQuantity($quantity);
                return $item;
            }
        }
        $items = $this->getItems();
        $item = new CartItem();
        $item->setDateAdded(new \DateTime);
        $item->setQuantity($quantity);
        $item->setProduct($product);
        $items[] = $item;
        $this->setItems($items);
        return $item;
    }

    public function removeProduct(Product $product): void
    {
        $items = [];
        foreach ($this->getItems() as $item) {
            if ($item->getProduct()->getId() !== $product->getId()) {
                $items[] = $item;
            }
        }
        $this->setItems($items);
    }

    public function getTotalWeight(): float
    {
        $weight = 0;
        foreach ($this->getItems() as $item) {
            $weight += $item->getProduct()->getPublishedDraft()->getWeight() * $item->getQuantity();
        }
        return $weight;
    }

    public function getItemTotalNet(): float
    {
        $total = 0;
        foreach ($this->getItems() as $item) {
            $total += $item->getProduct()->getPublishedDraft()->getPrice() * $item->getQuantity();
        }
        return $total;
    }

    public function getItemTotalGross(): float
    {
        $total = 0;
        foreach ($this->getItems() as $item) {
            $version = $item->getProduct()->getPublishedDraft();
            $total += $version->getVatRate()->addToPrice($version->getPrice()) * $item->getQuantity();
        }
        return $total;
    }

    public function getShippingCostNet(): ?float
    {
        $charges = $this->getDeliveryCharges();
        return $charges ? array_sum(array_column($charges, 'amount')) : null;
    }

    public function getShippingCostGross(): ?float
    {
        $charges = $this->getDeliveryCharges();
        if (!$charges) {
            return null;
        }
        $total = 0;
        foreach ($charges as $charge) {
            $total += $charge['amount'] * (1 + ($charge['vat_rate']?->getRate() ?? 0));
        }
        return $total;
    }

    /**
     * @return array<int, array{amount: float, vat_rate: ?ProductVatRate}>
     */
    private function getDeliveryCharges(): array
    {
        $charges = [];
        if ($this->getDeliveryGroups()) {
            foreach ($this->getDeliveryGroups() as $group) {
                array_push($charges, ...$group->getDeliveryCharges());
            }
            return $charges;
        }

        $delivery = $this->getDeliveryCost();
        if ($delivery) {
            $charges[] = ['amount' => $delivery->getCost(), 'vat_rate' => $delivery->getVatRate()];
        }
        $perUnit = false;
        try {
            StaticContainer::getContainer();
            $perUnit = (bool) ConfigHelper::getConfigValue('cart.delivery.fixed_price_per_unit', false);
        } catch (\RuntimeException $e) {
            if ($e->getMessage() !== 'Container instance not available') {
                throw $e;
            }
        }
        foreach ($this->getItems() as $item) {
            $version = $item->getProduct()->getPublishedDraft();
            if ($version->getDeliveryPrice() !== null) {
                $charges[] = [
                    'amount' => $version->getDeliveryPrice() * ($perUnit ? $item->getQuantity() : 1),
                    'vat_rate' => $delivery ? $delivery->getVatRate() : $version->getVatRate(),
                ];
            }
        }
        return $charges;
    }

    public function getVat(): float
    {
        $vat = 0;
        foreach ($this->getItems() as $item) {
            $version = $item->getProduct()->getPublishedDraft();
            $vat += $version->getPrice() * $item->getQuantity() * $version->getVatRate()->getRate();
        }
        foreach ($this->getDeliveryCharges() as $charge) {
            $vat += $charge['amount'] * ($charge['vat_rate']?->getRate() ?? 0);
        }
        foreach ($this->getDiscountVatBreakdown() as $discount) {
            $vat -= $discount['amount'] * ($discount['vat_rate']?->getRate() ?? 0);
        }
        return round($vat, 2);
    }

    public function getDeliveryCost(): ?DeliveryCost
    {
        if (!$this->getWeightsWithoutCosts()) {
            return null;
        }
        if (!$this->getShippingLocation() || !$this->getShippingLocation()->getCountry()) {
            return null;
        }
        if (!$this->getDeliverySpeed()) {
            return null;
        }
        $country = $this->getShippingLocation()->getCountry();
        return array_find(
            $this->getDeliverySpeed()->getCosts(),
            fn(DeliveryCost $cost) => $cost->getCountry()->getId() === $country->getId()
                && $cost->getSpeed()->getId() === $this->getDeliverySpeed()->getId()
                && $cost->getMinWeight() <= $this->getWeightsWithoutCosts()
                && $cost->getMaxWeight() >= $this->getWeightsWithoutCosts()
        );
    }

    public function getWeightsWithoutCosts(): float
    {
        $weight = 0;
        foreach ($this->getItems() as $item) {
            if ($item->getProduct()->getPublishedDraft()->getDeliveryPrice() === null) {
                $weight += $item->getProduct()->getPublishedDraft()->getWeight() * $item->getQuantity();
            }
        }
        return $weight;
    }

    public function getDiscount(): float
    {
        $discount = 0;
        foreach ($this->getDiscountLineItems() as $item) {
            $discount += $item['amount'];
        }
        return $discount;
    }

    /**
     * @return array<int, array{name: string, amount: float|null}>
     */
    public function getDiscountLineItems(): array
    {
        $result = [];
        $automaticNames = [];
        foreach ($this->getDiscountDetails() as $item) {
            if (isset($item['cart_item_id'])) {
                if (isset($automaticNames[$item['name']])) {
                    $index = $automaticNames[$item['name']];
                    $result[$index]['amount'] = round($result[$index]['amount'] + $item['amount'], 2);
                    continue;
                }
                $automaticNames[$item['name']] = count($result);
            }
            $result[] = ['name' => $item['name'], 'amount' => $item['amount']];
        }
        return $result;
    }

    /**
     * @return array<int, array{name: string, amount: float, free_delivery: bool, cart_item_id?: int}>
     */
    private function getDiscountDetails(): array
    {
        $lineItems = [];
        $net = $this->getItemTotalNet();
        $remainingGoods = max(0, $net);
        $remainingDelivery = max(0, $this->getShippingCostNet() ?? 0);
        $automatic = $this->getAutomaticDiscounts();
        foreach ($automatic as $discount) {
            $lineItems[] = ['name' => $discount['name'], 'amount' => $discount['amount_net'], 'free_delivery' => false, 'cart_item_id' => $discount['cart_item_id']];
            $remainingGoods = max(0, round($remainingGoods - $discount['amount_net'], 2));
        }
        $percentageBase = max(0, $remainingGoods);
        $codes = $this->getCodes();
        if ($automatic) {
            $codes = [];
            foreach (['percentage', 'amount', 'delivery'] as $type) {
                foreach ($this->getCodes() as $code) {
                    $base = $code->getCode()->getDiscount()->getBase();
                    if (($type === 'percentage' && $base->isPercentage()) || ($type === 'amount' && $base->isAmount()) || ($type === 'delivery' && $base->isFreeDelivery())) {
                        $codes[] = [$code, $type];
                    }
                }
            }
        } else {
            $codes = array_map(fn($code) => [$code, null], $codes);
        }
        foreach ($codes as [$code, $type]) {
            $discount = $code->getCode()->getDiscount();
            if ($net < ($discount->getMinSpend() ?? 0) || ($discount->getMaxSpend() !== null && $net > $discount->getMaxSpend())) {
                continue;
            }
            if (($type === null || $type === 'delivery') && $discount->getBase()->isFreeDelivery()) {
                $lineItems[] = ['name' => 'Free Delivery (' . $code->getCode()->getCode() . ')', 'amount' => $remainingDelivery, 'free_delivery' => true];
                $remainingDelivery = 0;
            }
            if (($type === null || $type === 'percentage') && $discount->getBase()->isPercentage()) {
                $amount = min($remainingGoods, max(0, round($percentageBase * (($discount->getAmount() ?? 0) / 100), 2)));
                $lineItems[] = ['name' => $discount->getName(), 'amount' => $amount, 'free_delivery' => false];
                $remainingGoods = max(0, round($remainingGoods - $amount, 2));
            }
            if (($type === null || $type === 'amount') && $discount->getBase()->isAmount()) {
                $amount = min($remainingGoods, max(0, round($discount->getAmount() ?? 0, 2)));
                $lineItems[] = ['name' => $discount->getName(), 'amount' => $amount, 'free_delivery' => false];
                $remainingGoods = max(0, round($remainingGoods - $amount, 2));
            }
        }
        return $lineItems;
    }

    /**
     * Allocate net discounts to the VAT rates of the charges they reduce.
     * These allocations are also persisted as discount lines when ordering.
     *
     * @return array<int, array{amount: float, vat_rate: ?ProductVatRate, name?: string, cart_item?: CartItem}>
     */
    public function getDiscountVatBreakdown(): array
    {
        $groups = [];
        $itemGroups = [];
        foreach ($this->getItems() as $item) {
            $version = $item->getProduct()->getPublishedDraft();
            $rate = $version->getVatRate();
            $key = $rate->getId() === null ? 'rate:' . $rate->getRate() : 'id:' . $rate->getId();
            $groups[$key] ??= ['amount' => 0, 'vat_rate' => $rate];
            $groups[$key]['amount'] += $version->getPrice() * $item->getQuantity();
            if ($item->getId() !== null) {
                $itemGroups[$item->getId()] = ['item' => $item, 'key' => $key];
            }
        }

        $allocations = [];
        $net = $this->getItemTotalNet();
        foreach ($this->getDiscountDetails() as $discount) {
            if (isset($discount['cart_item_id'])) {
                $group = $itemGroups[$discount['cart_item_id']];
                $groups[$group['key']]['amount'] -= $discount['amount'];
                $net -= $discount['amount'];
                $allocations[] = ['amount' => $discount['amount'], 'vat_rate' => $groups[$group['key']]['vat_rate'], 'name' => $discount['name'], 'cart_item' => $group['item']];
                continue;
            }
            if ($discount['free_delivery']) {
                if ($discount['amount'] > 0) {
                    foreach ($this->getDeliveryCharges() as $charge) {
                        $allocations[] = $charge;
                    }
                }
                continue;
            }
            if ($net <= 0) {
                $allocations[] = ['amount' => $discount['amount'], 'vat_rate' => null];
                continue;
            }
            // Cumulative rounding keeps allocations equal to the discount to the penny.
            $cumulativeNet = 0;
            $allocated = 0;
            foreach ($groups as $group) {
                $cumulativeNet += $group['amount'];
                $target = round($discount['amount'] * $cumulativeNet / $net, 2);
                $allocations[] = ['amount' => round($target - $allocated, 2), 'vat_rate' => $group['vat_rate']];
                $allocated = $target;
            }
        }
        return $allocations;
    }

    public function getGrandTotal(): float
    {
        return round($this->getItemTotalNet() + ($this->getShippingCostNet() ?? 0) - $this->getDiscount() + $this->getVat(), 2);
    }

    public function getGrandTotalPence(): int
    {
        return (int) round($this->getGrandTotal() * 100);
    }

    public function checkSpeed(): void
    {
        if ($this->getDeliverySpeed()) {
            foreach ($this->getAvailableSpeeds() as $speed) {
                if ($speed->getId() === $this->getDeliverySpeed()->getId()) {
                    return;
                }
            }
            $this->setDeliverySpeed(null);
            return;
        }

        if (count($this->getAvailableSpeeds()) > 0) {
            $this->setDeliverySpeed($this->getAvailableSpeeds()[0]);
        }
    }

    /**
     * @return array<int, array{'field': string, 'error': string}>
     */
    public function getValidationErrors(): array
    {
        $errors = [];
        if (empty($this->getItems())) {
            $errors[] = ['field' => 'items', 'error' => 'Cart must contain at least one item'];
        }
        if (!$this->getForename()) {
            $errors[] = ['field' => 'forename', 'error' => 'Forename is required'];
        }
        if (!$this->getSurname()) {
            $errors[] = ['field' => 'surname', 'error' => 'Surname is required'];
        }
        if (!$this->getTelephone()) {
            $errors[] = ['field' => 'telephone', 'error' => 'Telephone is required'];
        }
        if (!$this->getEmail()) {
            $errors[] = ['field' => 'email', 'error' => 'E-mail address is required'];
        }
        if (!$this->getShippingLocation()) {
            $errors[] = ['field' => 'shipping_location', 'error' => 'Shipping location is required'];
        }
        if (!$this->getBillingLocation()) {
            $errors[] = ['field' => 'billing_location', 'error' => 'Billing location is required'];
        }
        if ($this->getDeliveryGroups()) {
            foreach ($this->getDeliveryGroups() as $group) {
                if ($group->needsSpeed() && !$group->getSelectedSpeed()) {
                    $field = $group->getKey() === 'default' ? 'delivery_speed' : 'delivery_speed:' . $group->getCompanyId();
                    $errors[] = ['field' => $field, 'error' => 'Delivery type is required'];
                }
            }
        } elseif (!$this->getDeliverySpeed()) {
            foreach ($this->getItems() as $item) {
                if ($item->getProduct()->getPublishedDraft()->getDeliveryPrice() === null) {
                    $errors[] = ['field' => 'delivery_speed', 'error' => 'Delivery type is required'];
                    break;
                }
            }
        }

        return $errors;
    }

    public function isValid(): bool
    {
        return empty($this->getValidationErrors());
    }

    /**
     * @return CartStockReservation[]
     */
    public function getStockReservations(): array
    {
        return $this->stockReservations;
    }

    public function setStockReservations(array $stockReservations): void
    {
        $this->stockReservations = $stockReservations;
    }
}
