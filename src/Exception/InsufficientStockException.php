<?php

namespace Pantono\Cart\Exception;

final class InsufficientStockException extends NotEnoughStock
{
    /** @param array<int, array{product_id: int, requested: int, available: int}> $shortages */
    public function __construct(private readonly array $shortages, string $message = 'Not enough stock for some items in your basket')
    {
        if ($shortages === []) {
            throw new \InvalidArgumentException('At least one shortage is required');
        }
        parent::__construct($message);
    }

    /** @return non-empty-array<int, array{product_id: int, requested: int, available: int}> */
    public function getShortages(): array
    {
        return $this->shortages;
    }

    public function getProductId(): int
    {
        return $this->shortages[array_key_first($this->shortages)]['product_id'];
    }

    public function getAvailable(): int
    {
        return $this->shortages[array_key_first($this->shortages)]['available'];
    }
}