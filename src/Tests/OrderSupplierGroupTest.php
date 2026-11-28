<?php

namespace Pantono\Cart\Tests;

use Pantono\Cart\Model\Order;
use Pantono\Cart\Model\OrderLineItem;
use Pantono\Cart\Model\OrderLineItemType;
use Pantono\Cart\Model\OrderSupplierGroup;
use Pantono\Cart\Model\OrderSupplierGroupStatus;
use Pantono\Cart\Model\OrderItemStatus;
use Pantono\Cart\Model\OrderStatus;
use Pantono\Cart\Orders;
use Pantono\Cart\Repository\OrdersRepository;
use Pantono\Cart\Event\PostOrderItemsDispatchedEvent;
use Pantono\Hydrator\Hydrator;
use Pantono\Payments\Model\Payment;
use Pantono\Payments\Model\PaymentStatus;
use Pantono\Customers\Model\Company;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

class OrderSupplierGroupTest extends TestCase
{
    public function testSupplierGroupingAndCancelledItems(): void
    {
        $type = new OrderLineItemType();
        $type->setProduct(true);
        $type->setDelivery(false);
        $type->setDiscount(false);
        $cancelled = new OrderItemStatus();
        $cancelled->setCancelled(true);
        $cancelled->setDispatched(false);
        $company = new Company();
        $company->setId(42);
        $line = new OrderLineItem();
        $line->setType($type);
        $line->setCompany($company);
        $line->setPrice(5);
        $line->setQuantity(2);
        $other = new OrderLineItem();
        $other->setType($type);
        $other->setPrice(7);
        $other->setQuantity(1);
        $other->setStatus($cancelled);
        $order = new Order();
        $order->setItems([$line, $other]);
        $service = new Orders($this->createStub(OrdersRepository::class), $this->createStub(Hydrator::class), new EventDispatcher());
        $groups = $service->getSupplierGroups($order);
        self::assertCount(2, $groups);
        self::assertNull($groups[0]->getCompanyId());
        self::assertSame(OrderSupplierGroupStatus::Cancelled, $groups[0]->getStatus());
        self::assertSame(0, $groups[0]->getSubtotalPence());
        self::assertSame(42, $groups[1]->getCompanyId());
        self::assertSame(1000, $groups[1]->getSubtotalPence());
        self::assertSame([$line], $order->getLinesForCompany(42));
    }
    public function testGroupTotalsAndPaymentUnits(): void
    {
        $type = new OrderLineItemType();
        $type->setProduct(true);
        $type->setDelivery(false);
        $type->setDiscount(false);
        $line = new OrderLineItem();
        $line->setType($type);
        $line->setPrice(12.34);
        $line->setQuantity(2);
        $line->setCommissionRate(10);
        $order = new Order();
        $order->setItems([$line]);
        $group = new OrderSupplierGroup(null, [$line], []);
        self::assertSame(2468, $group->getSubtotalPence());
        self::assertSame(247, $group->getCommissionPence());
        self::assertSame(OrderSupplierGroupStatus::Pending, $group->getStatus());
        self::assertSame(2468, $order->getGrandTotalPence());
        self::assertFalse($order->isPaid());
        $status = new PaymentStatus();
        $status->setCompleted(true);
        $payment = new Payment();
        $payment->setStatus($status);
        $payment->setAmount(100);
        $order->setPayments([$payment]);
        self::assertFalse($order->isPaid());
        $payment->setAmount(2468);
        self::assertTrue($order->isPaid());
    }

    public function testDispatchValidationRollupAndEvent(): void
    {
        $pending = new OrderItemStatus();
        $pending->setDispatched(false);
        $pending->setCancelled(false);
        $dispatched = new OrderItemStatus();
        $dispatched->setDispatched(true);
        $dispatched->setCancelled(false);
        $hydrator = $this->createStub(Hydrator::class);
        $hydrator->method('lookupAll')->willReturn([$pending, $dispatched]);
        $hydrator->method('lookupRecord')->willReturnCallback(function (string $class, int $id) {
            $status = new OrderStatus();
            $status->setId($id);
            return $status;
        });
        $dispatcher = new EventDispatcher();
        $events = [];
        $dispatcher->addListener(PostOrderItemsDispatchedEvent::class, function ($event) use (&$events) {
            $events[] = $event;
        });
        $service = new class($this->createStub(OrdersRepository::class), $hydrator, $dispatcher) extends Orders {
            public int $saves = 0;

            public function saveOrder(Order $order): void
            {
                $this->saves++;
            }
        };
        $type = new OrderLineItemType();
        $type->setProduct(true);
        $type->setDelivery(false);
        $type->setDiscount(false);
        $first = new OrderLineItem();
        $first->setId(1);
        $first->setType($type);
        $first->setStatus($pending);
        $second = new OrderLineItem();
        $second->setId(2);
        $second->setType($type);
        $second->setStatus($pending);
        $order = new Order();
        $order->setItems([$first, $second]);
        try {
            $service->dispatchItems($order, null, 'Carrier', 'X', [1, 999]);
            self::fail('Invalid item must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame($pending, $first->getStatus());
            self::assertSame(0, $service->saves);
        }
        self::assertSame([$first], $service->dispatchItems($order, null, 'Carrier', 'X', [1]));
        self::assertSame(Orders::ORDER_STATUS_PARTIALLY_DISPATCHED, $order->getStatus()->getId());
        self::assertSame([$second], $service->dispatchItems($order, null, 'Carrier', 'Y'));
        self::assertSame(Orders::ORDER_STATUS_DISPATCHED, $order->getStatus()->getId());
        self::assertSame([], $service->dispatchItems($order, null, 'Carrier', 'Z'));
        self::assertSame(2, $service->saves);
        self::assertCount(2, $events);
        self::assertSame([$first], $events[0]->getItems());
    }
}
