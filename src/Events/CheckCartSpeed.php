<?php

namespace Pantono\Cart\Events;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Pantono\Cart\Event\PreCartSaveEvent;
use Pantono\Cart\Event\PostCartSaveEvent;
use Pantono\Cart\Model\DeliveryGroup;
use Pantono\Cart\Repository\ShoppingCartRepository;
use Pantono\Core\Helper\ConfigHelper;

class CheckCartSpeed implements EventSubscriberInterface
{
    public function __construct(private ShoppingCartRepository $repository)
    {
    }
    public static function getSubscribedEvents(): array
    {
        return [
            PreCartSaveEvent::class => [
                ['checkSpeed', 255]
            ],
            PostCartSaveEvent::class => ['saveSelections', 255]
        ];
    }

    public function checkSpeed(PreCartSaveEvent $event): void
    {
        $cart = $event->getCurrent();
        $groups = $cart->getDeliveryGroups();
        if (!$groups) {
            $cart->checkSpeed();
            return;
        }

        $updated = [];
        $cart->setDeliverySpeed(null);
        foreach ($groups as $group) {
            $selected = null;
            foreach ($group->getAvailableSpeeds() as $speed) {
                if ($group->getSelectedSpeed() !== null && $speed->getId() === $group->getSelectedSpeed()->getId()) {
                    $selected = $speed;
                    break;
                }
            }
            $selected ??= $group->getAvailableSpeeds()[0] ?? null;
            $cost = null;
            if ($selected && $group->needsSpeed()) {
                foreach ($selected->getCosts() as $candidate) {
                    if ($cart->getShippingLocation()?->getCountry() !== null
                        && $candidate->getCountry()?->getId() === $cart->getShippingLocation()->getCountry()->getId()
                        && $group->getWeight() >= $candidate->getMinWeight() && $group->getWeight() <= $candidate->getMaxWeight()) {
                        $cost = $candidate;
                        break;
                    }
                }
            }
            $updated[] = new DeliveryGroup($group->getCompanyId(), $group->getCompany(), $group->getItems(), $group->getAvailableSpeeds(), $selected, $cost, (bool) ConfigHelper::getConfigValue('cart.delivery.fixed_price_per_unit', false));
            if ($group->getCompanyId() === null) {
                $cart->setDeliverySpeed($selected);
            }
        }
        $cart->setDeliveryGroups($updated);
    }

    public function saveSelections(PostCartSaveEvent $event): void
    {
        $cart = $event->getCurrent();
        if ($cart->getId() === null) {
            return;
        }
        $table = (isset($_ENV['TABLE_PREFIX']) ? $_ENV['TABLE_PREFIX'] . '_' : '') . 'cart_delivery_selection';
        $db = $this->repository->getDb();
        $this->repository->beginTransaction();
        try {
            $prefix = isset($_ENV['TABLE_PREFIX']) ? $_ENV['TABLE_PREFIX'] . '_' : '';
            if ($db->getDoctrineConnection()->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) {
                $db->createQueryBuilder()->update($this->repository->quoteTable($prefix . 'cart'))->set('id', 'id')->where('id = :id')->setParameter('id', $cart->getId())->executeStatement();
            } else {
                $this->repository->selectSingleRowLock($prefix . 'cart', 'id', $cart->getId());
            }
            $db->delete($table, ['cart_id' => $cart->getId()]);
            foreach ($cart->getDeliveryGroups() as $group) {
                $speedId = $group->getSelectedSpeed()?->getId();
                if ($speedId !== null) {
                    $db->insert($table, ['cart_id' => $cart->getId(), 'group_key' => $group->getKey(), 'company_id' => $group->getCompanyId(), 'delivery_speed_id' => $speedId]);
                }
            }
            $this->repository->endTransaction();
        } catch (\Throwable $e) {
            $this->repository->rollback();
            throw $e;
        }
    }
}
