<?php
declare(strict_types=1);

use Pantono\Database\Migration\Base\BasePantonoMigration;

final class CartAutomaticDiscountSnapshotMigration extends BasePantonoMigration
{
    public function change(): void
    {
        $this->tablePrefix('cart')
            ->addColumn('automatic_discount_snapshot', 'text', ['null' => true])
            ->update();
    }
}