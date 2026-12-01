<?php
declare(strict_types=1);

use Pantono\Database\Migration\Base\BasePantonoMigration;

final class OrderLineDescriptionMigration extends BasePantonoMigration
{
    public function change(): void
    {
        $this->tablePrefix('order_line_item')
            ->addColumn('description', 'string', ['null' => true])
            ->update();
    }
}