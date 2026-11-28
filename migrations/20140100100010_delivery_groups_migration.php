<?php
declare(strict_types=1);

use Pantono\Database\Migration\Base\BasePantonoMigration;

final class DeliveryGroupsMigration extends BasePantonoMigration
{
    public function up(): void
    {
        $this->tablePrefix('delivery_speed')
            ->addLinkedColumn('company_id', $this->addTablePrefix('company'), 'id', ['null' => true], ['delete' => 'SET NULL'])
            ->addIndex('company_id')->update();
        $this->tablePrefix('cart_delivery_selection')
            ->addLinkedColumn('cart_id', $this->addTablePrefix('cart'), 'id')
            ->addColumn('group_key', 'string', ['limit' => 64])
            ->addLinkedColumn('company_id', $this->addTablePrefix('company'), 'id', ['null' => true], ['delete' => 'SET NULL'])
            ->addLinkedColumn('delivery_speed_id', $this->addTablePrefix('delivery_speed'), 'id')
            ->addIndex(['cart_id', 'group_key'], ['unique' => true])->create();
    }

    public function down(): void
    {
        $table = $this->getAdapter()->quoteTableName($this->addTablePrefix('cart_delivery_selection'));
        $this->execute("DROP TABLE $table");
        $this->tablePrefix('delivery_speed')->dropForeignKey('company_id')->removeIndex(['company_id'])->removeColumn('company_id')->update();
    }
}