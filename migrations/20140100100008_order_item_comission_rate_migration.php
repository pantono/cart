<?php
declare(strict_types=1);

use Pantono\Database\Migration\Base\BasePantonoMigration;

final class OrderItemCommissionRateMigration extends BasePantonoMigration
{
    public function change(): void
    {
        $this->tablePrefix('order_line_item')
            ->addColumn('commission_rate', 'decimal', ['precision' => 10, 'scale' => 2, 'null' => true])
            ->update();
    }
}
