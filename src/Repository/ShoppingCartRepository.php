<?php

namespace Pantono\Cart\Repository;

use Pantono\Database\Repository\DefaultRepository;
use Pantono\Cart\Model\Cart;
use Doctrine\DBAL\ArrayParameterType;
use Pantono\Payments\Model\Payment;

class ShoppingCartRepository extends DefaultRepository
{
    /**
     * @return array<mixed>|null
     */
    public function getActiveCartForSession(string $sessionId): ?array
    {
        $select = $this->getDb()->select('c.*')->from($this->pt('cart'), 'c')
            ->andWhere('c.session_id=:session_id')
            ->andWhere('c.order_id is null')
            ->setParameter('session_id', $sessionId);

        return $this->getDb()->fetchRow($select);
    }

    public function saveCart(Cart $cart): void
    {
        $this->saveModel($cart);
        $itemIds = [];
        foreach ($cart->getItems() as $item) {
            $item->setCartId($cart->getId());
            $this->saveModel($item);
            $itemIds[] = $item->getId();
        }
        $delete = $this->getDb()->createQueryBuilder()->delete($this->pt('cart_item'))->andWhere('cart_id=:cart_id')->setParameter('cart_id', $cart->getId());
        if (!empty($itemIds)) {
            $delete->andWhere('id not in (:ids)')
                ->setParameter('ids', $itemIds, ArrayParameterType::INTEGER);
        }
        $delete->executeQuery();

        $this->getDb()->delete($this->pt('cart_payment'), ['cart_id' => $cart->getId()]);
        foreach ($cart->getPayments() as $payment) {
            $this->getDb()->insert($this->pt('cart_payment'), ['cart_id' => $cart->getId(), 'payment_id' => $payment->getId()]);
        }

        $this->getDb()->delete($this->pt('cart_code'), ['cart_id' => $cart->getId()]);
        foreach ($cart->getCodes() as $code) {
            $this->getDb()->insert($this->pt('cart_code'), ['cart_id' => $cart->getId(), 'code_id' => $code->getCode()->getId(), 'date_added' => $code->getDateAdded()->format('Y-m-d H:i:s')]);
        }
    }

    /**
     * @return array<int, mixed>
     */
    public function getActiveSpecialOffersForProduct(int $productId, ?\DateTimeInterface $date = null): array
    {
        if (!$date) {
            $date = new \DateTime();
        }
        $select = $this->getDb()->select('so.*')->from($this->pt('special_offer_product'), 'sop')
            ->innerJoin('sop', $this->pt('special_offer'), 'so', 'sop.special_offer_id=so.id')
            ->andWhere('so.start_date <= :start_date')
            ->andWhere('so.end_date >= :end_date')
            ->andWhere('sop.product_version_id=:product_version_id')
            ->setParameter('start_date', $date->format('Y-m-d H:i:s'))
            ->setParameter('end_date', $date->format('Y-m-d H:i:s'))
            ->setParameter('product_version_id', $productId);

        return $this->getDb()->fetchAll($select);
    }

    /**
     * @param Cart $cart
     * @return array<int, mixed>
     */
    public function getCodesForCart(Cart $cart): array
    {
        return $this->selectRowsByValues('cart_code', ['cart_id' => $cart->getId()]);
    }

    /**
     * @param Cart $cart
     * @return array<int, mixed>
     */
    public function getPaymentsForCart(Cart $cart): array
    {
        $select = $this->getDb()->select('p.*')->from($this->pt('cart_payment'), 'cp')
            ->innerJoin('cp', $this->pt('payment'), 'p', 'cp.payment_id=p.id')
            ->andWhere('cp.cart_id=:id')
            ->setParameter('id', $cart->getId());

        return $this->getDb()->fetchAll($select);
    }

    /**
     * @return array<int, mixed>
     */
    public function getActiveSpeeds(): array
    {
        return $this->selectRowsByValues($this->pt('delivery_speed'), ['live' => 1]);
    }

    /**
     * @return array<mixed>|null
     */
    public function getCartFromPayment(Payment $payment): ?array
    {
        $select = $this->getDb()->select('c.*')->from($this->pt('cart_payment'), 'cp')
            ->innerJoin('cp', $this->pt('cart'), 'c', 'cp.cart_id=c.id')
            ->andWhere('cp.payment_id=:id')
            ->setParameter('id', $payment->getId());

        return $this->getDb()->fetchRow($select);
    }

    public function getActiveStockReservationsForProductId(int $id, ?int $excludeCartId = null, ?\DateTimeInterface $now = null): int
    {
        $select = $this->getDb()->select('COALESCE(SUM(sr.quantity), 0) as count')->from($this->pt('cart_stock_reservation'), 'sr')
            ->andWhere('sr.product_id=:id')
            ->andWhere('sr.date_expires > :now')
            ->setParameter('id', $id)
            ->setParameter('now', ($now ?? new \DateTimeImmutable())->format('Y-m-d H:i:s'));
        if ($excludeCartId !== null) {
            $select->andWhere('sr.cart_id != :cart_id')->setParameter('cart_id', $excludeCartId);
        }

        $count = $this->getDb()->fetchRow($select);
        if (!$count) {
            return 0;
        }
        return (int)$count['count'];
    }

    public function upsertStockReservation(int $cartId, int $productId, int $quantity, \DateTimeInterface $reservedAt, \DateTimeInterface $expiresAt): void
    {
        if ($quantity < 0) {
            throw new \InvalidArgumentException('Quantity cannot be negative');
        }
        $this->beginTransaction();
        try {
            $lock = $this->getDb()->createQueryBuilder()->update($this->pt('product'))
                ->set('stock_holding', 'stock_holding')->where('id = :id')->setParameter('id', $productId);
            $lock->executeStatement();
            $this->removeStockReservation($cartId, $productId);
            if ($quantity > 0) {
                $this->getDb()->insert($this->pt('cart_stock_reservation'), [
                    'cart_id' => $cartId, 'product_id' => $productId, 'quantity' => $quantity,
                    'date_reserved' => $reservedAt->format('Y-m-d H:i:s'),
                    'date_expires' => $expiresAt->format('Y-m-d H:i:s'),
                ]);
            }
            $this->endTransaction();
        } catch (\Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    public function removeStockReservation(int $cartId, int $productId): int
    {
        return $this->getDb()->delete($this->pt('cart_stock_reservation'), ['cart_id' => $cartId, 'product_id' => $productId]);
    }

    public function releaseCartReservations(int $cartId): int
    {
        return $this->getDb()->delete($this->pt('cart_stock_reservation'), ['cart_id' => $cartId]);
    }

    public function releaseExpiredReservations(?\DateTimeInterface $now = null): int
    {
        return $this->getDb()->createQueryBuilder()->delete($this->pt('cart_stock_reservation'))
            ->where('date_expires <= :now')->setParameter('now', ($now ?? new \DateTimeImmutable())->format('Y-m-d H:i:s'))
            ->executeStatement();
    }

    public function decrementStock(int $productId, int $quantity, int $orderId, string $reference, bool $allowOversell = false): bool
    {
        if ($quantity <= 0 || $orderId <= 0) {
            throw new \InvalidArgumentException('Quantity and saved order ID must be positive');
        }
        $this->beginTransaction();
        try {
            $update = $this->getDb()->createQueryBuilder()->update($this->pt('product'))
                ->set('stock_holding', 'stock_holding - :quantity')
                ->where('id = :id')->setParameter('quantity', $quantity)->setParameter('id', $productId);
            if (!$allowOversell) {
                $update->andWhere('stock_holding >= :minimum')->setParameter('minimum', $quantity);
            }
            if ($update->executeStatement() !== 1) {
                $this->endTransaction();
                return false;
            }
            $this->getDb()->insert($this->pt('product_stock_movement'), [
                'product_id' => $productId, 'order_id' => $orderId,
                'date' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'value' => -$quantity, 'comments' => 'Order ' . $reference,
            ]);
            $this->endTransaction();
            return true;
        } catch (\Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }
}
