<?php

namespace Pantono\Cart;

use Pantono\Cart\Repository\OrdersRepository;
use Pantono\Hydrator\Hydrator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Pantono\Cart\Model\Order;
use Pantono\Cart\Filter\OrderFilter;
use Pantono\Payments\Model\Payment;
use Pantono\Cart\Event\PreOrderSaveEvent;
use Pantono\Cart\Event\PostOrderSaveEvent;
use Pantono\Cart\Model\OrderStatus;
use Pantono\Cart\Model\OrderFolder;
use Pantono\Authentication\Model\User;
use Pantono\Cart\Model\OrderNote;
use Pantono\Cart\Event\PreOrderNoteSaveEvent;
use Pantono\Cart\Event\PostOrderNoteSaveEvent;
use Pantono\Cart\Model\OrderFlagType;
use Pantono\Cart\Model\OrderItemStatus;
use Pantono\Cart\Model\OrderLineItem;
use Pantono\Cart\Model\OrderSupplierGroup;
use Pantono\Cart\Event\PostOrderItemsDispatchedEvent;
use Pantono\Cart\Event\PostOrderItemsCancelledEvent;
use Pantono\Core\Helper\ConfigHelper;

class Orders
{
    private OrdersRepository $repository;
    private Hydrator $hydrator;
    private EventDispatcher $dispatcher;
    public const int LINE_TYPE_PRODUCT = 1;
    public const int LINE_TYPE_DELIVERY = 2;
    public const int LINE_TYPE_DISCOUNT = 3;
    public const int LINE_STATUS_PENDING = 1;
    public const int LINE_STATUS_DISPATCHED = 2;
    public const int LINE_STATUS_CANCELLED = 3;

    public const int ORDER_STATUS_PENDING = 1;
    public const int ORDER_STATUS_PREPARING = 2;
    public const int ORDER_STATUS_DISPATCHED = 3;
    public const int ORDER_STATUS_CANCELLED = 4;
    public const int ORDER_STATUS_PARTIALLY_DISPATCHED = 5;

    public function __construct(OrdersRepository $repository, Hydrator $hydrator, EventDispatcher $dispatcher)
    {
        $this->repository = $repository;
        $this->hydrator = $hydrator;
        $this->dispatcher = $dispatcher;
    }

    public function getStatusById(int $id): ?OrderStatus
    {
        return $this->hydrator->lookupRecord(OrderStatus::class, $id);
    }

    public function getDispatchedLineStatus(): ?OrderItemStatus
    {
        foreach ($this->hydrator->lookupAll(OrderItemStatus::class) as $status) {
            if ($status->isDispatched() && !$status->isCancelled()) {
                return $status;
            }
        }
        return null;
    }

    public function getCancelledLineStatus(): ?OrderItemStatus
    {
        foreach ($this->hydrator->lookupAll(OrderItemStatus::class) as $status) {
            if ($status->isCancelled()) {
                return $status;
            }
        }
        return null;
    }

    /** @return OrderSupplierGroup[] */
    public function getSupplierGroups(Order $order): array
    {
        $groups = [];
        foreach ($order->getItems() as $line) {
            if (!$line->getType()?->isProduct()) {
                continue;
            }
            $id = $line->getCompany()?->getId();
            $key = $id === null ? 'default' : (string)$id;
            $groups[$key] ??= ['id' => $id, 'items' => [], 'delivery' => []];
            $groups[$key]['items'][] = $line;
        }
        foreach ($order->getItems() as $line) {
            if (!$line->getType()?->isDelivery()) {
                continue;
            }
            $id = $line->getCompany()?->getId();
            $key = $id === null ? 'default' : (string)$id;
            if (!isset($groups[$key])) {
                error_log('Order delivery line has no matching supplier group; assigning it to the store group.');
                $key = 'default';
                $groups[$key] ??= ['id' => null, 'items' => [], 'delivery' => []];
            }
            $groups[$key]['delivery'][] = $line;
        }
        uasort($groups, fn(array $a, array $b) => ($a['id'] ?? PHP_INT_MIN) <=> ($b['id'] ?? PHP_INT_MIN));
        return array_values(array_map(fn(array $group) => new OrderSupplierGroup($group['id'], $group['items'], $group['delivery']), $groups));
    }

    public function rollUpOrderStatus(Order $order): bool
    {
        $products = array_values(array_filter($order->getItems(), fn(OrderLineItem $line) => $line->getType()?->isProduct()));
        if (!$products) {
            return false;
        }
        $active = array_values(array_filter($products, fn(OrderLineItem $line) => !$line->getStatus()?->isCancelled()));
        $dispatched = count(array_filter($active, fn(OrderLineItem $line) => $line->getStatus()?->isDispatched()));
        $id = match (true) {
            !$active => self::ORDER_STATUS_CANCELLED,
            $dispatched === count($active) => self::ORDER_STATUS_DISPATCHED,
            $dispatched > 0 => self::ORDER_STATUS_PARTIALLY_DISPATCHED,
            default => null,
        };
        if ($id === null || $order->getStatus()?->getId() === $id) {
            return false;
        }
        $status = $this->getStatusById($id);
        if ($status === null) {
            return false;
        }
        $order->setStatus($status);
        return true;
    }

    /**
     * @param int[]|null $itemIds
     * @return OrderLineItem[]
     */
    public function dispatchItems(Order $order, ?int $companyId, string $carrier, string $trackingNumber, ?array $itemIds = null, ?\DateTimeInterface $dispatchedAt = null): array
    {
        $products = array_values(array_filter($order->getLinesForCompany($companyId), fn(OrderLineItem $line) => $line->getType()?->isProduct()));
        $changed = [];
        if ($itemIds !== null) {
            foreach (array_unique($itemIds) as $id) {
                $found = null;
                foreach ($products as $line) {
                    if ($line->getId() === $id) {
                        $found = $line;
                        break;
                    }
                }
                if ($found === null || $found->getStatus()?->isCancelled()) {
                    throw new \InvalidArgumentException('Invalid or cancelled supplier product line: ' . $id);
                }
                $changed[] = $found;
            }
        } else {
            $changed = array_values(array_filter($products, fn(OrderLineItem $line) => !$line->getStatus()?->isCancelled() && !$line->getStatus()?->isDispatched()));
        }
        if (!$changed) {
            return [];
        }
        $status = $this->getDispatchedLineStatus();
        if ($status === null) {
            throw new \RuntimeException('No dispatched line status is configured');
        }
        $date = $dispatchedAt ?? new \DateTimeImmutable();
        foreach ($changed as $line) {
            $line->setStatus($status);
            $line->setDateDispatched($date);
            $line->setTrackingType($carrier);
            $line->setTrackingNumber($trackingNumber);
        }
        $remaining = array_filter($products, fn(OrderLineItem $line) => !$line->getStatus()?->isCancelled() && !$line->getStatus()?->isDispatched());
        if (!$remaining) {
            foreach ($order->getLinesForCompany($companyId) as $line) {
                if ($line->getType()?->isDelivery()) {
                    $line->setStatus($status);
                }
            }
        }
        $this->rollUpOrderStatus($order);
        $this->saveOrder($order);
        $this->dispatcher->dispatch(new PostOrderItemsDispatchedEvent($order, $companyId, $changed, $carrier, $trackingNumber));
        return $changed;
    }

    public function restockLineItem(OrderLineItem $line, int $quantity, ?string $reason = null): void
    {
        $productId = $line->getProductVersion()?->getProductId();
        if (!$line->getType()?->isProduct() || !$line->getId() || !$productId || $quantity < 1) {
            throw new \InvalidArgumentException('A saved product line and positive quantity are required');
        }
        $this->repository->beginTransaction();
        try {
            $restocked = $this->repository->restock($line->getId(), $line->getOrderId(), $productId, $quantity, $reason);
            $this->repository->endTransaction();
        } catch (\Throwable $e) {
            $this->repository->rollback();
            throw $e;
        }
        $line->setRestockedQuantity($restocked);
    }

    /**
     * @param int[] $itemIds
     * @return OrderLineItem[]
     */
    public function cancelItems(Order $order, array $itemIds, bool $restock = true, ?string $reason = null): array
    {
        if (!$order->getId()) {
            throw new \InvalidArgumentException('A saved order is required');
        }
        $items = [];
        foreach (array_unique($itemIds) as $id) {
            $found = null;
            foreach ($order->getItems() as $line) {
                if ($line->getId() === $id && $line->getType()?->isProduct()) {
                    $found = $line;
                    break;
                }
            }
            if (!$found) {
                throw new \InvalidArgumentException('Invalid product line: ' . $id);
            }
            $items[] = $found;
        }
        if (!$items) {
            return [];
        }
        $status = $this->getCancelledLineStatus();
        if (!$status || !$status->getId()) {
            throw new \RuntimeException('No cancelled line status is configured');
        }
        $originalStatus = $order->getStatus();
        $original = [];
        foreach ($order->getItems() as $line) {
            $original[] = [$line, $line->getStatus(), $line->getRestockedQuantity()];
        }
        $this->repository->beginTransaction();
        try {
            $rows = $this->repository->lockOrderLines($order->getId());
            $persisted = [];
            foreach ($rows as $row) {
                $persisted[(int)$row['id']] = $row;
            }
            if (count($persisted) !== count($order->getItems())) {
                throw new \RuntimeException('Order lines have changed; reload the order');
            }
            foreach ($order->getItems() as $line) {
                $row = $persisted[$line->getId()] ?? null;
                if (!$row || ($row['status_id'] === null ? null : (int)$row['status_id']) !== $line->getStatus()?->getId()
                    || (int)$row['quantity'] !== $line->getQuantity()
                    || (int)$row['restocked_quantity'] !== $line->getRestockedQuantity()
                    || (int)$row['deducted_stock_quantity'] !== $line->getStockDeductedQuantity()) {
                    throw new \RuntimeException('Order lines have changed; reload the order');
                }
            }
            $changed = [];
            $previous = null;
            foreach ($items as $line) {
                if ($line->getStatus()?->isCancelled()) {
                    continue;
                }
                if (!$changed) {
                    $previous = $this->getOrderById($order->getId());
                }
                $quantity = min($line->getQuantity(), $line->getStockDeductedQuantity()) - $line->getRestockedQuantity();
                if ($restock && ConfigHelper::getConfigValue('cart.stock.decrement_on_order', false) && $quantity > 0) {
                    $this->restockLineItem($line, $quantity, $reason);
                }
                $line->setStatus($status);
                $changed[] = $line;
            }
            if ($changed) {
                $this->rollUpOrderStatus($order);
                $event = new PreOrderSaveEvent();
                $event->setCurrent($order);
                $event->setPrevious($previous);
                $this->dispatcher->dispatch($event);
                $this->repository->saveCancellation($order, $changed);
                $event = new PostOrderSaveEvent();
                $event->setCurrent($order);
                $event->setPrevious($previous);
                $this->dispatcher->dispatch($event);
            }
            $this->repository->endTransaction();
        } catch (\Throwable $e) {
            $this->repository->rollback();
            foreach ($original as [$line, $oldStatus, $oldRestocked]) {
                $line->setStatus($oldStatus);
                $line->setRestockedQuantity($oldRestocked);
            }
            $order->setStatus($originalStatus);
            throw $e;
        }
        if ($changed) {
            $this->dispatcher->dispatch(new PostOrderItemsCancelledEvent($order, $changed, $reason));
        }
        return $changed;
    }

    public function getFolderById(int $id): ?OrderFolder
    {
        return $this->hydrator->lookupRecord(OrderFolder::class, $id);
    }

    /**
     * @return OrderFolder[]
     */
    public function getAllFolders(): array
    {
        return $this->hydrator->hydrateSet(OrderFolder::class, $this->repository->getAllFolders());
    }

    /**
     * @return OrderStatus[]
     */
    public function getAllStatuses(): array
    {
        return $this->hydrator->hydrateSet(OrderStatus::class, $this->repository->getAllStatuses());
    }

    public function getOrderById(int $id): ?Order
    {
        return $this->hydrator->lookupRecord(Order::class, $id);
    }

    public function getOrderByRef(string $ref): ?Order
    {
        return $this->hydrator->hydrate(Order::class, $this->repository->getOrderByRef($ref));
    }

    /**
     * @param OrderFilter $filter
     * @return Order[]
     */
    public function getOrdersByFilter(OrderFilter $filter): array
    {
        return $this->hydrator->hydrateSet(Order::class, $this->repository->getOrdersByFilter($filter));
    }

    /**
     * @param Order $order
     * @return Payment[]
     */
    public function getPaymentsForOrder(Order $order): array
    {
        return $this->hydrator->hydrateSet(Payment::class, $this->repository->getPaymentsForOrder($order));
    }

    public function saveOrder(Order $order): void
    {
        if (ConfigHelper::getConfigValue('cart.orders.auto_roll_up_status', false)) {
            $this->rollUpOrderStatus($order);
        }
        $previous = $order->getId() ? $this->getOrderById($order->getId()) : null;
        $event = new PreOrderSaveEvent();
        $event->setCurrent($order);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);

        $this->repository->saveOrder($order);

        $event = new PostOrderSaveEvent();
        $event->setCurrent($order);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);
    }

    public function addNoteToOrder(Order $order, User $user, string $noteText): OrderNote
    {
        $note = new OrderNote();
        $note->setOrderId($order->getId());
        $note->setDate(new \DateTimeImmutable());
        $note->setUser($user);
        $note->setNote($noteText);

        $this->saveOrderNote($note);
        return $note;
    }

    public function saveOrderNote(OrderNote $note): void
    {
        $previous = $note->getId() ? $this->hydrator->lookupRecord(OrderNote::class, $note->getId()) : null;
        $event = new PreOrderNoteSaveEvent();
        $event->setCurrent($note);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);

        $this->repository->saveModel($note);

        $event = new PostOrderNoteSaveEvent();
        $event->setCurrent($note);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);
    }

    public function getOrderFromPayment(Payment $payment): ?Order
    {
        return $this->hydrator->hydrate(Order::class, $this->repository->getOrderFromPayment($payment));
    }

    public function getOrderFlagTypeById(int $id): ?OrderFlagType
    {
        return $this->hydrator->lookupRecord(OrderFlagType::class, $id);
    }

    public function getOrderFlagTypeByName(string $name): ?OrderFlagType
    {
        return $this->hydrator->hydrate(OrderFlagType::class, $this->repository->getOrderFlagTypeByName($name));
    }

    /**
     * @return OrderFlagType[]
     */
    public function getAllOrderFlagTypes(): array
    {
        return $this->hydrator->lookupAll(OrderFlagType::class);
    }
}
