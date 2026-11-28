<?php

namespace Pantono\Cart\Repository;

use Pantono\Database\Repository\DefaultRepository;
use Pantono\Cart\Filter\OrderFilter;
use Pantono\Cart\Model\Order;
use Pantono\Core\Helper\ConfigHelper;
use Doctrine\DBAL\ArrayParameterType;
use Pantono\Payments\Model\Payment;

class OrdersRepository extends DefaultRepository
{

    public function restock(int $lineId, int $orderId, int $productId, int $quantity, ?string $reason): int
    {
        if ($quantity < 1) {
            throw new \InvalidArgumentException('Restock quantity must be positive');
        }
        $line = $this->getDb()->createQueryBuilder()->update($this->pt('order_line_item'))
            ->set('restocked_quantity', 'COALESCE(restocked_quantity, 0) + :quantity')
            ->where('id = :id')->andWhere('order_id = :order_id')
            ->andWhere('product_version_id IN (SELECT id FROM ' . $this->pt('product_version') . ' WHERE product_id = :product_id)')
            ->andWhere('COALESCE(restocked_quantity, 0) + :amount <= COALESCE(deducted_stock_quantity, 0)')
            ->andWhere('COALESCE(restocked_quantity, 0) + :amount2 <= quantity')
            ->setParameter('quantity', $quantity)->setParameter('amount', $quantity)->setParameter('amount2', $quantity)
            ->setParameter('id', $lineId)->setParameter('order_id', $orderId)->setParameter('product_id', $productId);
        if ($line->executeStatement() !== 1) {
            throw new \InvalidArgumentException('Restock exceeds verified deductions or line does not exist');
        }
        $updated = $this->getDb()->createQueryBuilder()->update($this->pt('product'))
            ->set('stock_holding', 'stock_holding + :quantity')->where('id = :id')
            ->setParameter('quantity', $quantity)->setParameter('id', $productId)->executeStatement();
        if ($updated !== 1) {
            throw new \RuntimeException('Product not found for restock');
        }
        $this->getDb()->insert($this->pt('product_stock_movement'), [
            'product_id' => $productId, 'order_id' => $orderId,
            'date' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            'value' => $quantity, 'comments' => $reason ?? 'Order restock',
        ]);
        $row = $this->getDb()->fetchRow($this->getDb()->select('restocked_quantity')->from($this->pt('order_line_item'))->where('id = :id')->setParameter('id', $lineId));
        return (int)$row['restocked_quantity'];
    }

    /** @return array<int, array<string, mixed>> */
    public function lockOrderLines(int $orderId): array
    {
        $connection = $this->getDb()->getDoctrineConnection();
        $table = $this->pt('order_line_item');
        $sql = 'SELECT id, status_id, quantity, restocked_quantity, deducted_stock_quantity FROM ' . $table . ' WHERE order_id = ? ORDER BY id';
        if (!$connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) {
            $sql .= ' FOR UPDATE';
        }
        return $connection->fetchAllAssociative($sql, [$orderId]);
    }

    /** @param \Pantono\Cart\Model\OrderLineItem[] $lines */
    public function saveCancellation(Order $order, array $lines): void
    {
        foreach ($lines as $line) {
            $this->getDb()->update($this->pt('order_line_item'), ['status_id' => $line->getStatus()->getId()], ['id' => $line->getId(), 'order_id' => $order->getId()]);
        }
        $this->getDb()->update($this->pt('order'), ['status_id' => $order->getStatus()?->getId()], ['id' => $order->getId()]);
    }

    /**
     * @return array<int,mixed>
     */
    public function getOrdersByFilter(OrderFilter $filter): array
    {
        $orderTable = $this->appendTablePrefix('order');
        $lineItemTable = $this->appendTablePrefix('order_line_item');
        $productVersionTable = $this->appendTablePrefix('product_version');
        $productTable = $this->appendTablePrefix('product');

        $select = $this->getDb()->select('o.*')->from($orderTable, 'o')
            ->innerJoin('o', $lineItemTable, 'i', 'o.id = i.order_id')
            ->innerJoin('i', $productVersionTable, 'pv', 'i.product_version_id = pv.id')
            ->innerJoin('pv', $productTable, 'p', 'pv.product_id = p.id')
            ->addOrderBy($filter->getOrder(), $filter->getDirection())
            ->groupBy('o.id');


        $filter->applyColumnsToQueryBuilder($select);
        if ($filter->getCustomer() !== null) {
            $select->andWhere('o.customer_id=:customer_id')
                ->setParameter('customer_id', $filter->getCustomer()->getId());
        }
        if ($filter->getCompany() !== null) {
            $select->andWhere('pv.company_id=:company_id')
                ->setParameter('company_id', $filter->getCompany()->getId());
        }
        if ($filter->getCompanyIds() !== null) {
            $select->andWhere('pv.company_id in (:companies)')
                ->setParameter('companies', $filter->getCompanyIds(), ArrayParameterType::INTEGER);
        }
        if ($filter->getDatePlacedStart() !== null) {
            $select->andWhere('o.date_created >= :date_placed_start')
                ->setParameter('date_placed_start', $filter->getDatePlacedStart()->format('Y-m-d H:i:s'));
        }
        if ($filter->getDatePlacedEnd() !== null) {
            $select->andWhere('o.date_created <= :date_placed_end')
                ->setParameter('date_placed_end', $filter->getDatePlacedEnd()->format('Y-m-d H:i:s'));
        }
        if ($filter->getStatus() !== null) {
            $select->andWhere('o.status_id=:status_id')
                ->setParameter('status_id', $filter->getStatus()->getId());
        }
        if ($filter->getFolder() !== null) {
            $select->where('o.order_folder_id=:folder_id')
                ->setParameter('folder_id', $filter->getFolder()->getId());
        }
        if ($filter->getName() !== null) {
            $select->andWhere('o.name LIKE :name')
                ->setParameter('name', '%' . $filter->getName() . '%');
        }
        if ($filter->getOrderRef() !== null) {
            $select->andWhere('o.order_ref LIKE :order_ref')
                ->setParameter('order_ref', '%' . $filter->getOrderRef() . '%');
        }
        if ($filter->getProductSearch() !== null) {
            $select->andWhere('(pv.title LIKE :product_search or p.code like :product_search')
                ->setParameter('product_search', '%' . $filter->getProductSearch() . '%');
        }

        $this->applyCountAndLimit($select, $filter);

        return $this->getDb()->fetchAll($select);
    }

    /**
     * @return array<int,mixed>
     */
    public function getPaymentsForOrder(Order $order): array
    {
        $select = $this->getDb()->select('p.*')->from($this->appendTablePrefix('order_payment'), 'op')
            ->innerJoin('op', 'payment', 'p', 'op.payment_id = p.id')
            ->andWhere('op.order_id=:order_id')
            ->setParameter('order_id', $order->getId());

        return $this->getDb()->fetchAll($select);
    }

    public function saveOrder(Order $order): void
    {
        $this->getDb()->beginTransaction();
        try {
            $orderTable = $this->appendTablePrefix('order');
            $id = $this->insertOrUpdate($orderTable, 'id', $order->getId(), $order->getAllData());
            if ($id) {
                $order->setId($id);
            }

            if (!$order->getReference()) {
                $prefix = ConfigHelper::getConfigValue('order.reference_prefix', 'REF');
                $order->setReference($prefix . $order->getId());
                $this->getDb()->update($orderTable, ['reference' => $order->getReference()], ['id' => $order->getId()]);
            }
            $itemIds = [];
            $deleteQb = $this->getDb()->createQueryBuilder()
                ->delete($this->appendTablePrefix('order_line_item'))
                ->andWhere('order_id=:id')
                ->setParameter('id', $order->getId());
            foreach ($order->getItems() as $item) {
                $item->setOrderId($order->getId());
                $itemId = $this->insertOrUpdate($this->appendTablePrefix('order_line_item'), 'id', $item->getId(), $item->getAllData());
                if ($itemId) {
                    $item->setId($itemId);
                }
                $itemIds[] = $item->getId();
            }
            if (!empty($itemIds)) {
                $deleteQb->andWhere('id not in (:ids)')
                    ->setParameter('ids', $itemIds, ArrayParameterType::INTEGER);
            }
            $deleteQb->executeQuery();

            $this->getDb()->delete($this->appendTablePrefix('order_payment'), ['order_id' => $order->getId()]);
            foreach ($order->getPayments() as $payment) {
                $this->getDb()->insert($this->appendTablePrefix('order_payment'), ['order_id' => $order->getId(), 'payment_id' => $payment->getId()]);
            }

            $this->getDb()->delete($this->appendTablePrefix('order_flag'), ['order_id' => $order->getId()]);
            foreach ($order->getFlags() as $flag) {
                $this->getDb()->insert($this->appendTablePrefix('order_flag'), ['order_id' => $order->getId(), 'flag_type_id' => $flag->getId()]);
            }
            $this->getDb()->endTransaction();
        } catch (\Throwable $exception) {
            $this->getDb()->rollback();
            throw $exception;
        }
    }

    /**
     * @return array<int,mixed>
     */
    public function getAllFolders(): array
    {
        return $this->selectAll($this->pt('order_folder'));
    }

    /**
     * @return ?array<mixed>
     */
    public function getOrderByRef(string $reference): ?array
    {
        return $this->selectSingleRow($this->pt('order'), 'reference', $reference);
    }

    /**
     * @return array<int,mixed>
     */
    public function getAllStatuses(): array
    {
        return $this->selectAll($this->pt('order_status'));
    }

    /**
     * @return array<string,mixed>|null
     */
    public function getOrderFromPayment(Payment $payment): ?array
    {
        $select = $this->getDb()->select('o.*')->from('order_payment', 'op')
            ->innerJoin('op', $this->quoteTable('order'), 'o', 'o.id=op.order_id')
            ->andWhere('op.payment_id = :payment_id')
            ->setParameter('payment_id', $payment->getId());

        return $this->getDb()->fetchRow($select);
    }

    /**
     * @return ?array<int, mixed>
     */
    public function getOrderFlagTypeByName(string $name): ?array
    {
        return $this->selectSingleRow('order_flag_type', 'name', $name);
    }
}
