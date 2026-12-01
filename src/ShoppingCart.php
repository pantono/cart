<?php

namespace Pantono\Cart;

use Pantono\Hydrator\Hydrator;
use Pantono\Cart\Repository\ShoppingCartRepository;
use Pantono\Cart\Model\Cart;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Pantono\Cart\Event\PreCartSaveEvent;
use Pantono\Cart\Event\PostCartSaveEvent;
use Pantono\Cart\Model\CartItem;
use Pantono\Products\Model\SpecialOffer;
use Pantono\Authentication\Model\User;
use Pantono\Customers\Customers;
use Pantono\Cart\Model\CartCode;
use Pantono\Payments\Model\Payment;
use Pantono\Cart\Model\DeliverySpeed;
use Pantono\Cart\Model\DeliveryCost;
use Pantono\Cart\Model\DeliveryEstimate;
use Pantono\Cart\Event\PreDeliverySpeedSaveEvent;
use Pantono\Cart\Event\PostDeliverySpeedSaveEvent;
use Pantono\Cart\Event\PreDeliveryCostSaveEvent;
use Pantono\Cart\Event\PostDeliveryCostSaveEvent;
use Pantono\Cart\Event\PreDeliveryEstimateSaveEvent;
use Pantono\Cart\Event\PostDeliveryEstimateSaveEvent;
use Pantono\Cart\Model\Order;
use Pantono\Cart\Model\OrderLineItem;
use Pantono\Cart\Model\OrderLineItemType;
use Pantono\Cart\Model\OrderItemStatus;
use Pantono\Cart\Exception\CartValidationFailedException;
use Pantono\Cart\Model\OrderStatus;
use Pantono\Products\Model\ProductVersion;
use Pantono\Cart\Event\PreAddProductToCartEvent;
use Pantono\Cart\Event\PostAddProductToCartEvent;
use Pantono\Cart\Model\CartStockReservation;
use Pantono\Cart\Model\DeliveryGroup;
use Pantono\Cart\Event\ResolveDeliveryGroupEvent;
use Pantono\Cart\Event\ResolveLineCommissionEvent;
use Pantono\Cart\Exception\DeliverySpeedNotAvailableException;
use Pantono\Core\Helper\ConfigHelper;
use Pantono\Customers\Model\Company;
use Pantono\Products\Model\Product;
use Pantono\Cart\Exception\InsufficientStockException;
use Pantono\Cart\Repository\OrdersRepository;
use Pantono\Products\ProductDiscounts;
use Pantono\Products\Exception\DiscountCodeInvalidException;
use Pantono\Cart\Event\CartAutomaticDiscountsEvent;

class ShoppingCart
{
    private ShoppingCartRepository $repository;
    private Hydrator $hydrator;
    private EventDispatcher $dispatcher;
    private Customers $customers;
    private ProductDiscounts $discounts;

    public function __construct(
        ShoppingCartRepository $repository,
        Hydrator               $hydrator,
        EventDispatcher        $dispatcher,
        Customers              $customers,
        ProductDiscounts       $discounts
    )
    {
        $this->repository = $repository;
        $this->hydrator = $hydrator;
        $this->dispatcher = $dispatcher;
        $this->customers = $customers;
        $this->discounts = $discounts;
    }

    public function getActiveCartForSession(string $sessionId): ?Cart
    {
        return $this->prepareCart($this->hydrator->hydrate(Cart::class, $this->repository->getActiveCartForSession($sessionId)));
    }

    public function getCartById(int $id): ?Cart
    {
        return $this->prepareCart($this->hydrator->lookupRecord(Cart::class, $id));
    }

    private function prepareCart(?Cart $cart): ?Cart
    {
        $cart?->setDefaultAutomaticDiscountProvider(fn(Cart $cart) => $this->getAutomaticDiscountsForCart($cart));
        return $cart;
    }

    /** @return array<int, array{cart_item_id: int, name: string, amount_net: float}> */
    public function getAutomaticDiscountsForCart(Cart $cart): array
    {
        $event = new CartAutomaticDiscountsEvent($cart);
        $this->dispatcher->dispatch($event);
        return $event->getDiscounts();
    }

    public function snapshotAutomaticDiscountsForPayment(Cart $cart): void
    {
        $this->prepareCart($cart);
        $cart->snapshotAutomaticDiscounts();
        $this->saveCart($cart);
    }

    public function getOrCreateCartForSession(string $sessionId, ?User $user = null): Cart
    {
        $cart = $this->getActiveCartForSession($sessionId);
        if (!$cart) {
            $cart = new Cart();
            $this->prepareCart($cart);
            $cart->setSessionId($sessionId);
            $cart->setDateUpdated(new \DateTime);
            $cart->setDateCreated(new \DateTime);
            if ($user) {
                $cart->setUser($user);
                $customer = $this->customers->getCustomerByUserId($user->getId());
                if ($customer) {
                    foreach ($customer->getLocations() as $location) {
                        if ($location->isDefaultBilling()) {
                            $cart->setBillingLocation($location->getLocation());
                        }
                        if ($location->isDefaultShipping()) {
                            $cart->setShippingLocation($location->getLocation());
                        }
                    }
                }
            }
            $this->saveCart($cart);
        }
        return $cart;
    }

    /**
     * @return SpecialOffer[]
     */
    public function getActiveSpecialOffersForCartItem(CartItem $cartItem): array
    {
        return $this->hydrator->hydrateSet(SpecialOffer::class, $this->repository->getActiveSpecialOffersForProduct($cartItem->getProduct()->getId()));
    }

    /**
     * @param Cart $cart
     * @return CartCode[]
     */
    public function getCodesForCart(Cart $cart): array
    {
        return $this->hydrator->hydrateSet(CartCode::class, $this->repository->getCodesForCart($cart));
    }

    /**
     * @return array<int, array{code: \Pantono\Products\Model\DiscountCode, reason: string, message: string}>
     */
    public function validateCodes(Cart $cart, ?int $customerId): array
    {
        $removed = [];
        $valid = [];
        $goodsNetPence = (int)round($cart->getItemTotalNet() * 100);
        foreach ($cart->getCodes() as $cartCode) {
            $code = $cartCode->getCode();
            $current = $code->getId() === null ? $code : $this->discounts->getDiscountCodeById($code->getId());
            try {
                if ($current === null) {
                    throw new DiscountCodeInvalidException(DiscountCodeInvalidException::INACTIVE, "This code isn't available.");
                }
                $this->discounts->validateCode($current, $customerId, $goodsNetPence);
                $cartCode->setCode($current);
                $valid[] = $cartCode;
            } catch (DiscountCodeInvalidException $exception) {
                $removed[] = ['code' => $code, 'reason' => $exception->getReason(), 'message' => $exception->getMessage()];
            }
        }
        if ($removed) {
            $cart->setCodes($valid);
            $this->saveCart($cart);
        }
        return $removed;
    }

    /**
     * @param Cart $cart
     * @return Payment[]
     */
    public function getPaymentsForCart(Cart $cart): array
    {
        return $this->hydrator->hydrateSet(Payment::class, $this->repository->getPaymentsForCart($cart));
    }

    /**
     * @param Cart $cart
     * @return DeliverySpeed[]
     */
    public function getAvailableSpeedsForCart(Cart $cart): array
    {
        $speeds = [];
        $weight = $cart->getTotalWeight();
        if (!$cart->getShippingLocation()) {
            return [];
        }
        foreach ($this->getActiveSpeeds() as $speed) {
            $available = false;
            foreach ($speed->getCosts() as $cost) {
                if ($cost->getCountry()->getId() !== $cart->getShippingLocation()->getCountry()->getId()) {
                    continue;
                }
                if ($weight >= $cost->getMinWeight() && $weight <= $cost->getMaxWeight()) {
                    $available = true;
                }
            }
            if ($available) {
                $speeds[] = $speed;
            }
        }
        return $speeds;
    }

    /**
     * @return DeliveryGroup[]
     */
    public function getDeliveryGroups(Cart $cart): array
    {
        $groupByCompany = (bool) ConfigHelper::getConfigValue('cart.delivery.group_by_company', false);
        $itemsByCompany = [];
        foreach ($cart->getItems() as $item) {
            $version = $item->getProduct()->getPublishedDraft();
            $event = new ResolveDeliveryGroupEvent($cart, $item, $version?->getCompany()?->getId());
            $this->dispatcher->dispatch($event);
            $companyId = $groupByCompany ? $event->getCompanyId() : null;
            $key = $companyId === null ? 'default' : 'company:' . $companyId;
            $itemsByCompany[$key]['companyId'] = $companyId;
            $itemsByCompany[$key]['items'][] = $item;
        }
        if (!$itemsByCompany) {
            return [];
        }
        uasort($itemsByCompany, static fn(array $a, array $b) => ($a['companyId'] ?? -1) <=> ($b['companyId'] ?? -1));

        $selections = [];
        if ($cart->getId() !== null) {
            $table = (isset($_ENV['TABLE_PREFIX']) ? $_ENV['TABLE_PREFIX'] . '_' : '') . 'cart_delivery_selection';
            foreach ($this->repository->selectRowsByValues($table, ['cart_id' => $cart->getId()]) as $selection) {
                $selections[$selection['group_key']] = (int) $selection['delivery_speed_id'];
            }
        }
        $speeds = $cart->getShippingLocation()?->getCountry() ? $this->getActiveSpeeds() : [];
        $groups = [];
        foreach ($itemsByCompany as $key => $data) {
            $companyId = $data['companyId'];
            $company = $companyId === null ? null : $this->hydrator->lookupRecord(Company::class, $companyId);
            if ($companyId !== null && !$company) {
                throw new \InvalidArgumentException('Delivery group company not found: ' . $companyId);
            }
            $weight = 0.0;
            $needsSpeed = false;
            foreach ($data['items'] as $item) {
                $version = $item->getProduct()->getPublishedDraft();
                if (!$version || $version->getDeliveryPrice() === null) {
                    $needsSpeed = true;
                    $weight += ($version?->getWeight() ?? 0) * $item->getQuantity();
                }
            }
            $companySpeeds = array_values(array_filter($speeds, static fn(DeliverySpeed $speed) => $speed->getCompany()?->getId() === $companyId));
            if ($companyId !== null && !$companySpeeds && ConfigHelper::getConfigValue('cart.delivery.fallback_to_shared_speeds', true)) {
                $companySpeeds = array_values(array_filter($speeds, static fn(DeliverySpeed $speed) => $speed->getCompany() === null));
            }
            $available = [];
            $costs = [];
            foreach ($companySpeeds as $speed) {
                foreach ($speed->getCosts() as $cost) {
                    if ($cost->getCountry()?->getId() === $cart->getShippingLocation()?->getCountry()?->getId()
                        && $weight >= $cost->getMinWeight() && $weight <= $cost->getMaxWeight()) {
                        $available[] = $speed;
                        $costs[$speed->getId()] = $cost;
                        break;
                    }
                }
            }
            $selectedId = $selections[$key] ?? ($key === 'default' ? $cart->getDeliverySpeed()?->getId() : null);
            $selected = null;
            foreach ($available as $speed) {
                if ($speed->getId() === $selectedId && $selectedId !== null) {
                    $selected = $speed;
                    break;
                }
            }
            $cost = $selected && $needsSpeed ? ($costs[$selected->getId()] ?? null) : null;
            $groups[] = new DeliveryGroup($companyId, $company, $data['items'], $available, $selected, $cost, (bool) ConfigHelper::getConfigValue('cart.delivery.fixed_price_per_unit', false));
        }
        return $groups;
    }

    public function setDeliverySpeedForGroup(Cart $cart, ?int $companyId, int $speedId): void
    {
        foreach ($this->getDeliveryGroups($cart) as $group) {
            if ($group->getCompanyId() !== $companyId) {
                continue;
            }
            foreach ($group->getAvailableSpeeds() as $speed) {
                if ($speed->getId() !== $speedId) {
                    continue;
                }
                if ($cart->getId() === null) {
                    throw new \InvalidArgumentException('Cart must be saved before selecting a delivery speed');
                }
                $prefix = isset($_ENV['TABLE_PREFIX']) ? $_ENV['TABLE_PREFIX'] . '_' : '';
                $db = $this->repository->getDb();
                $criteria = ['cart_id' => $cart->getId(), 'group_key' => $group->getKey()];
                $this->repository->beginTransaction();
                try {
                    $this->lockCartRow($cart->getId());
                    $existing = $this->repository->selectRowsByValues($prefix . 'cart_delivery_selection', $criteria);
                    $values = ['company_id' => $companyId, 'delivery_speed_id' => $speedId];
                    if ($existing) {
                        $db->update($prefix . 'cart_delivery_selection', $values, $criteria);
                    } else {
                        $db->insert($prefix . 'cart_delivery_selection', $criteria + $values);
                    }
                    if ($companyId === null) {
                        $db->update($prefix . 'cart', ['delivery_speed_id' => $speedId], ['id' => $cart->getId()]);
                    }
                    $this->repository->endTransaction();
                } catch (\Throwable $e) {
                    $this->repository->rollback();
                    throw $e;
                }
                if ($companyId === null) {
                    $cart->setDeliverySpeed($speed);
                }
                $cart->setDeliveryGroups($this->getDeliveryGroups($cart));
                return;
            }
        }
        throw new DeliverySpeedNotAvailableException('Delivery speed is not available for this group');
    }

    /**
     * @return DeliverySpeed[]
     */
    public function getAvailableSpeedsForOrder(Order $order): array
    {
        $speeds = [];
        $weight = $order->getTotalWeight();
        if (!$order->getDeliveryLocation()) {
            return [];
        }
        foreach ($this->getActiveSpeeds() as $speed) {
            $available = false;
            foreach ($speed->getCosts() as $cost) {
                if ($cost->getCountry()->getId() !== $order->getDeliveryLocation()->getCountry()->getId()) {
                    continue;
                }
                if ($weight >= $cost->getMinWeight() && $weight <= $cost->getMaxWeight()) {
                    $available = true;
                }
            }
            if ($available) {
                $speeds[] = $speed;
            }
        }
        return $speeds;
    }


    /**
     * @return DeliverySpeed[]
     */
    public function getActiveSpeeds(): array
    {
        return $this->hydrator->hydrateSet(DeliverySpeed::class, $this->repository->getActiveSpeeds());
    }

    public function saveCartStockReservation(CartStockReservation $reservation): void
    {
        $this->repository->saveModel($reservation);
    }

    public function getStockReservationCountForProductId(int $id): int
    {
        return $this->repository->getActiveStockReservationsForProductId($id);
    }

    public function getAvailableStock(Product $product, ?Cart $excludeCart = null): int
    {
        return $product->getStockHolding() - $this->repository->getActiveStockReservationsForProductId($product->getId(), $excludeCart?->getId());
    }

    public function holdStock(Cart $cart, Product $product, int $quantity): void
    {
        if ($quantity < 0) {
            throw new \InvalidArgumentException('Quantity cannot be negative');
        }
        $minutes = (int)ConfigHelper::getConfigValue('cart.stock.hold_minutes', 0);
        if ($minutes <= 0) {
            return;
        }
        if (!$cart->getId() || !$product->getId()) {
            throw new \InvalidArgumentException('Cart and product must be saved');
        }
        $now = new \DateTimeImmutable();
        $this->repository->upsertStockReservation($cart->getId(), $product->getId(), $quantity, $now, $now->modify('+' . $minutes . ' minutes'));
    }

    public function releaseExpiredReservations(?\DateTimeInterface $now = null): int
    {
        return $this->repository->releaseExpiredReservations($now);
    }

    public function assertStockAvailable(Cart $cart): void
    {
        $shortages = [];
        foreach ($cart->getItems() as $item) {
            $product = $item->getProduct();
            $available = $product->getPublishedDraft() ? max(0, $this->getAvailableStock($product, $cart)) : 0;
            if ($item->getQuantity() > $available) {
                $shortages[] = ['product_id' => $product->getId(), 'requested' => $item->getQuantity(), 'available' => $available];
            }
        }
        if ($shortages) {
            throw new InsufficientStockException($shortages);
        }
    }

    public function removeProductFromCart(Cart $cart, Product $product): void
    {
        $this->repository->beginTransaction();
        try {
            $cart->removeProduct($product);
            if ($cart->getId() && $product->getId()) {
                $this->repository->removeStockReservation($cart->getId(), $product->getId());
            }
            $this->saveCart($cart);
            $this->repository->endTransaction();
        } catch (\Throwable $e) {
            $this->repository->rollback();
            throw $e;
        }
    }

    public function addProductToCart(ProductVersion $version, Cart $cart, int $quantity): void
    {
        $event = new PreAddProductToCartEvent();
        $event->setCart($cart);
        $event->setVersion($version);
        $event->setQuantity($quantity);
        $this->dispatcher->dispatch($event);

        $product = $version->getParentProduct();
        $this->repository->beginTransaction();
        try {
            $table = (isset($_ENV['TABLE_PREFIX']) ? $_ENV['TABLE_PREFIX'] . '_' : '') . 'product';
            $this->repository->getDb()->createQueryBuilder()->update($this->repository->quoteTable($table))
                ->set('stock_holding', 'stock_holding')->where('id = :id')->setParameter('id', $product->getId())->executeStatement();
            $row = $this->repository->selectSingleRow($table, 'id', $product->getId());
            if (!$row) {
                throw new \RuntimeException('Product no longer exists');
            }
            $product->setStockHolding((int)$row['stock_holding']);
            $available = max(0, $this->getAvailableStock($product, $cart));
            if ($quantity <= 0) {
                throw new \InvalidArgumentException('Quantity must be positive');
            }
            if ($quantity > $available) {
                throw new InsufficientStockException([['product_id' => $product->getId(), 'requested' => $quantity, 'available' => $available]]);
            }
            $cart->addProduct($product, $quantity);
            $this->saveCart($cart);
            $this->repository->endTransaction();
        } catch (\Throwable $e) {
            $this->repository->rollback();
            throw $e;
        }

        $event = new PostAddProductToCartEvent();
        $event->setCart($cart);
        $event->setVersion($version);
        $event->setQuantity($quantity);
        $this->dispatcher->dispatch($event);
    }

    public function saveDeliverySpeed(DeliverySpeed $speed): void
    {
        $previous = $speed->getId() ? $this->hydrator->lookupRecord(DeliverySpeed::class, $speed->getId()) : null;
        $event = new PreDeliverySpeedSaveEvent();
        $event->setCurrent($speed);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);

        $this->repository->saveModel($speed);

        $event = new PostDeliverySpeedSaveEvent();
        $event->setCurrent($speed);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);
    }

    public function saveDeliveryCost(DeliveryCost $cost): void
    {
        $previous = $cost->getId() ? $this->hydrator->lookupRecord(DeliveryCost::class, $cost->getId()) : null;
        $event = new PreDeliveryCostSaveEvent();
        $event->setCurrent($cost);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);

        $this->repository->saveModel($cost);

        $event = new PostDeliveryCostSaveEvent();
        $event->setCurrent($cost);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);
    }

    public function saveDeliveryEstimate(DeliveryEstimate $estimate): void
    {
        $previous = $estimate->getId() ? $this->hydrator->lookupRecord(DeliveryEstimate::class, $estimate->getId()) : null;
        $event = new PreDeliveryEstimateSaveEvent();
        $event->setCurrent($estimate);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);

        $this->repository->saveModel($estimate);

        $event = new PostDeliveryEstimateSaveEvent();
        $event->setCurrent($estimate);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);
    }

    public function saveCart(Cart $cart): void
    {
        $this->prepareCart($cart);
        $previous = $cart->getId() ? $this->hydrator->lookupRecord(Cart::class, $cart->getId()) : null;
        $event = new PreCartSaveEvent();
        $event->setCurrent($cart);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);

        $this->repository->saveCart($cart);

        if (!$cart->getOrder()) {
            $items = $cart->getItems();
            usort($items, static fn(CartItem $a, CartItem $b) => $a->getProduct()->getId() <=> $b->getProduct()->getId());
            foreach ($items as $item) {
                $this->holdStock($cart, $item->getProduct(), $item->getQuantity());
            }
        }

        $event = new PostCartSaveEvent();
        $event->setCurrent($cart);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);
    }

    /**
     * Standalone conversion returns an unsaved order; use placeOrder() for atomic conversion and linking.
     *
     * @param null|callable(OrderLineItem, CartItem): ?float $commissionRateResolver
     */
    public function convertCartToOrder(Cart $cart, ?callable $commissionRateResolver = null): Order
    {
        if (!$cart->getId() && $cart->getOrder()) {
            return $cart->getOrder();
        }
        if (!$cart->getId()) {
            return $this->buildOrderFromCart($cart, $commissionRateResolver);
        }
        $connection = $this->repository->getDb()->getDoctrineConnection();
        $this->repository->beginTransaction();
        try {
            $row = $this->lockCartRow($cart->getId());
            if (!empty($row['order_id'])) {
                $existing = $this->hydrator->lookupRecord(Order::class, (int)$row['order_id']);
                if (!$existing) {
                    throw new \RuntimeException('Linked order not found');
                }
                $this->repository->endTransaction();
                return $existing;
            }
            $order = $this->buildOrderFromCart($cart, $commissionRateResolver);
            $this->repository->endTransaction();
            return $order;
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $this->repository->rollback();
            }
            throw $e;
        }
    }

    /** @param null|callable(OrderLineItem, CartItem): ?float $commissionRateResolver */
    private function buildOrderFromCart(Cart $cart, ?callable $commissionRateResolver): Order
    {
        if ($cart->isValid() === false) {
            throw new CartValidationFailedException($cart->getValidationErrors());
        }
        $order = new Order();
        $statusId = Orders::ORDER_STATUS_PENDING;
        $orderStatus = $this->hydrator->lookupRecord(OrderStatus::class, $statusId);
        if ($orderStatus) {
            $order->setStatus($orderStatus);
        }
        $order->setDateUpdated(new \DateTimeImmutable());
        $order->setDateCreated(new \DateTimeImmutable());
        $order->setBillingLocation($cart->getBillingLocation());
        $order->setDeliveryLocation($cart->getShippingLocation());
        $groups = $cart->getDeliveryGroups();
        $order->setDeliverySpeed($groups ? $groups[0]->getSelectedSpeed() : $cart->getDeliverySpeed());
        $order->setForename($cart->getForename());
        $order->setSurname($cart->getSurname());
        $order->setEmail($cart->getEmail());
        $order->setTelephone($cart->getTelephone());
        if ($cart->getUser()) {
            $customer = $this->customers->getCustomerByUserId($cart->getUser()->getId());
            if ($customer) {
                $order->setCustomer($customer);
            }
        }
        $itemTypeProduct = $this->hydrator->lookupRecord(OrderLineItemType::class, Orders::LINE_TYPE_PRODUCT);
        $lineTypePending = $this->hydrator->lookupRecord(OrderItemStatus::class, Orders::LINE_STATUS_PENDING);
        foreach ($cart->getItems() as $item) {
            $version = $item->getProduct()->getPublishedDraft();
            $lineItem = new OrderLineItem();
            $lineItem->setType($itemTypeProduct);
            $lineItem->setProductVersion($version);
            $lineItem->setQuantity($item->getQuantity());
            $lineItem->setPrice($version->getPrice());
            $lineItem->setStatus($lineTypePending);
            $lineItem->setVatRate($version->getVatRate());
            if ($version->getCompany()) {
                $lineItem->setCompany($version->getCompany());
            }
            $commission = new ResolveLineCommissionEvent($cart, $item, $lineItem, $commissionRateResolver ? $commissionRateResolver($lineItem, $item) : null);
            $this->dispatcher->dispatch($commission);
            $lineItem->setCommissionRate($commission->getCommissionRate());
            $order->addItem($lineItem);
        }
        $itemTypeDelivery = $this->hydrator->lookupRecord(OrderLineItemType::class, Orders::LINE_TYPE_DELIVERY);
        if ($groups) {
            foreach ($groups as $group) {
                $cost = $group->getDeliveryCost();
                foreach ($group->getItems() as $item) {
                    $version = $item->getProduct()->getPublishedDraft();
                    if ($version->getDeliveryPrice() === null) {
                        continue;
                    }
                    $lineItem = new OrderLineItem();
                    $lineItem->setType($itemTypeDelivery);
                    $lineItem->setQuantity(ConfigHelper::getConfigValue('cart.delivery.fixed_price_per_unit', false) ? $item->getQuantity() : 1);
                    $lineItem->setProductVersion($version);
                    $lineItem->setPrice($version->getDeliveryPrice());
                    $lineItem->setVatRate($version->getVatRate());
                    $lineItem->setCompany($group->getCompany());
                    $lineItem->setDeliverySpeed($group->getSelectedSpeed());
                    $lineItem->setStatus($lineTypePending);
                    $order->addItem($lineItem);
                }
                if ($cost) {
                    $lineItem = new OrderLineItem();
                    $lineItem->setType($itemTypeDelivery);
                    $lineItem->setQuantity(1);
                    $lineItem->setPrice($cost->getCost());
                    $lineItem->setVatRate($cost->getVatRate());
                    $lineItem->setCompany($group->getCompany());
                    $lineItem->setDeliverySpeed($group->getSelectedSpeed());
                    $lineItem->setStatus($lineTypePending);
                    $order->addItem($lineItem);
                }
            }
        } else {
            foreach ($cart->getItems() as $item) {
                $version = $item->getProduct()->getPublishedDraft();
                if ($version->getDeliveryPrice() === null) {
                    continue;
                }
                $lineItem = new OrderLineItem();
                $lineItem->setType($itemTypeDelivery);
                $lineItem->setQuantity(ConfigHelper::getConfigValue('cart.delivery.fixed_price_per_unit', false) ? $item->getQuantity() : 1);
                $lineItem->setProductVersion($version);
                $lineItem->setPrice($version->getDeliveryPrice());
                $lineItem->setVatRate($cart->getDeliveryCost() ? $cart->getDeliveryCost()->getVatRate() : $version->getVatRate());
                $lineItem->setDeliverySpeed($cart->getDeliverySpeed());
                $lineItem->setStatus($lineTypePending);
                $order->addItem($lineItem);
            }
            if ($cart->getDeliveryCost()) {
                $lineItem = new OrderLineItem();
                $lineItem->setType($itemTypeDelivery);
                $lineItem->setQuantity(1);
                $lineItem->setPrice($cart->getDeliveryCost()->getCost());
                $lineItem->setVatRate($cart->getDeliveryCost()->getVatRate());
                $lineItem->setDeliverySpeed($cart->getDeliverySpeed());
                $lineItem->setStatus($lineTypePending);
                $order->addItem($lineItem);
            }
        }

        foreach ($cart->getDiscountVatBreakdown() as $discount) {
            if ($discount['amount'] == 0) {
                continue;
            }
            $lineItem = new OrderLineItem();
            $itemTypeDiscount = $this->hydrator->lookupRecord(OrderLineItemType::class, Orders::LINE_TYPE_DISCOUNT);
            $lineItem->setType($itemTypeDiscount);
            $lineItem->setQuantity(1);
            $lineItem->setPrice($discount['amount']);
            $lineItem->setVatRate($discount['vat_rate']);
            $lineItem->setDescription($discount['name'] ?? null);
            $lineItem->setProductVersion(($discount['cart_item'] ?? null)?->getProduct()->getPublishedDraft());
            $order->addItem($lineItem);
        }

        $order->setPayments($cart->getPayments());

        return $order;
    }

    /** @return array<mixed> */
    private function lockCartRow(int $cartId): array
    {
        $db = $this->repository->getDb();
        $table = (isset($_ENV['TABLE_PREFIX']) ? $_ENV['TABLE_PREFIX'] . '_' : '') . 'cart';
        if ($db->getDoctrineConnection()->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) {
            $db->createQueryBuilder()->update($this->repository->quoteTable($table))->set('id', 'id')->where('id = :id')->setParameter('id', $cartId)->executeStatement();
            $row = $this->repository->selectSingleRow($table, 'id', $cartId);
        } else {
            $row = $this->repository->selectSingleRowLock($table, 'id', $cartId);
        }
        if (!$row) {
            throw new \RuntimeException('Cart no longer exists');
        }
        return $row;
    }

    /** @param null|callable(OrderLineItem, CartItem): ?float $commissionRateResolver */
    public function placeOrder(Cart $cart, ?callable $commissionRateResolver = null): Order
    {
        if (!$cart->getId()) {
            throw new \InvalidArgumentException('Cart must be saved before placing an order');
        }
        $db = $this->repository->getDb();
        $connection = $db->getDoctrineConnection();
        $this->repository->beginTransaction();
        try {
            $row = $this->lockCartRow($cart->getId());
            if (!empty($row['order_id'])) {
                $order = $this->hydrator->lookupRecord(Order::class, (int)$row['order_id']);
                if (!$order) {
                    throw new \RuntimeException('Linked order not found');
                }
                $this->repository->endTransaction();
                $cart->setOrder($order);
                return $order;
            }
            $order = $this->buildOrderFromCart($cart, $commissionRateResolver);
            $deduct = (bool)ConfigHelper::getConfigValue('cart.stock.decrement_on_order', false);
            $oversell = (bool)ConfigHelper::getConfigValue('cart.stock.allow_oversell', false);
            $products = [];
            if ($deduct) {
                foreach ($cart->getItems() as $item) {
                    $products[$item->getProduct()->getId()] = $item->getProduct();
                }
                ksort($products);
                foreach ($products as $id => $product) {
                    $productTable = $this->repository->quoteTable((isset($_ENV['TABLE_PREFIX']) ? $_ENV['TABLE_PREFIX'] . '_' : '') . 'product');
                    $db->createQueryBuilder()->update($productTable)->set('stock_holding', 'stock_holding')->where('id = :id')->setParameter('id', $id)->executeStatement();
                    $productRow = $this->repository->selectSingleRow((isset($_ENV['TABLE_PREFIX']) ? $_ENV['TABLE_PREFIX'] . '_' : '') . 'product', 'id', $id);
                    if (!$productRow) {
                        throw new \RuntimeException('Product no longer exists');
                    }
                    $products[$id] = ['product' => $product, 'stock' => (int)$productRow['stock_holding']];
                }
                if (!$oversell) {
                    $shortages = [];
                    foreach ($cart->getItems() as $item) {
                        $product = $item->getProduct();
                        $available = $product->getPublishedDraft() ? max(0, $products[$product->getId()]['stock'] - $this->repository->getActiveStockReservationsForProductId($product->getId(), $cart->getId())) : 0;
                        if ($item->getQuantity() > $available) {
                            $shortages[] = ['product_id' => $product->getId(), 'requested' => $item->getQuantity(), 'available' => $available];
                        }
                    }
                    if ($shortages) {
                        throw new InsufficientStockException($shortages);
                    }
                }
            }
            $orders = new Orders(new OrdersRepository($db), $this->hydrator, $this->dispatcher);
            $orders->saveOrder($order);
            if ($deduct) {
                foreach ($order->getItems() as $line) {
                    if (!$line->getType()?->isProduct()) {
                        continue;
                    }
                    $product = $line->getProductVersion()->getParentProduct();
                    $quantity = $line->getQuantity();
                    if (!$this->repository->decrementStock($product->getId(), $quantity, $order->getId(), $order->getReference(), $oversell)) {
                        throw new InsufficientStockException([['product_id' => $product->getId(), 'requested' => $quantity, 'available' => max(0, $products[$product->getId()]['stock'])]]);
                    }
                    $products[$product->getId()]['stock'] -= $quantity;
                    $line->setStockDeductedQuantity($quantity);
                    $this->repository->saveModel($line);
                }
            }
            $cart->setOrder($order);
            $this->saveCart($cart);
            if ((int)ConfigHelper::getConfigValue('cart.stock.hold_minutes', 0) > 0) {
                $this->repository->releaseCartReservations($cart->getId());
            }
            $this->repository->endTransaction();
            foreach ($products as $entry) {
                $entry['product']->setStockHolding($entry['stock']);
            }
            if ($deduct) {
                foreach ($order->getItems() as $line) {
                    if ($line->getType()?->isProduct() && $line->getProductVersion()) {
                        $product = $line->getProductVersion()->getParentProduct();
                        $product->setStockHolding($products[$product->getId()]['stock']);
                    }
                }
            }
            return $order;
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $this->repository->rollback();
            }
            $cart->setOrder(null);
            throw $e;
        }
    }

    public function getCartFromPayment(Payment $payment): ?Cart
    {
        return $this->prepareCart($this->hydrator->hydrate(Cart::class, $this->repository->getCartFromPayment($payment)));
    }
}
