<?php

namespace Pantono\Cart\Model;

use Pantono\Contracts\Attributes\DatabaseTable;
use Pantono\Contracts\Attributes\Database\OneToMany;
use Pantono\Contracts\Application\Interfaces\SavableInterface;
use Pantono\Database\Traits\SavableModel;
use Pantono\Customers\Model\Company;
use Pantono\Contracts\Attributes\Database\OneToOne;
use Pantono\Contracts\Attributes\FieldName;

#[DatabaseTable('delivery_speed')]
class DeliverySpeed implements SavableInterface
{
    use SavableModel;

    private ?int $id = null;
    private string $name;
    private bool $live;
    #[OneToOne(targetModel: Company::class), FieldName('company_id')]
    private ?Company $company = null;
    /**
     * @var DeliveryCost[]
     */
    #[OneToMany(targetModel: DeliveryCost::class, mappedBy: 'speed_id')]
    private array $costs = [];

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function isLive(): bool
    {
        return $this->live;
    }

    public function setLive(bool $live): void
    {
        $this->live = $live;
    }

    public function getCompany(): ?Company
    {
        return $this->company;
    }

    public function setCompany(?Company $company): void
    {
        $this->company = $company;
    }

    /**
     * @return DeliveryCost[]
     */
    public function getCosts(): array
    {
        return $this->costs;
    }

    public function setCosts(array $costs): void
    {
        $this->costs = $costs;
    }
}
