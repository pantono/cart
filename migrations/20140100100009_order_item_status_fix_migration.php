<?php
declare(strict_types=1);

use Pantono\Database\Migration\Base\BasePantonoMigration;

final class OrderItemStatusFixMigration extends BasePantonoMigration
{
    public function up(): void
    {
        $status = $this->getAdapter()->quoteTableName($this->addTablePrefix('order_item_status'));
        $marker = $this->addTablePrefix('cart_status_migration_state');
        $this->table($marker)->addColumn('dispatched_changed', 'boolean')->addColumn('cancelled_id', 'integer', ['null' => true])->create();
        $changed = $this->fetchRow("SELECT id FROM $status WHERE id = 2 AND name = 'Dispatched' AND dispatched = FALSE") !== false;
        $this->execute("UPDATE $status SET dispatched = TRUE WHERE id = 2 AND name = 'Dispatched' AND dispatched = FALSE");
        $cancelledId = null;
        if ($this->fetchRow("SELECT id FROM $status WHERE cancelled = TRUE") === false) {
            $row = ['name' => 'Cancelled', 'dispatched' => 0, 'cancelled' => 1];
            if ($this->fetchRow("SELECT id FROM $status WHERE id = 3") === false) {
                $row['id'] = 3;
            }
            $this->tablePrefix('order_item_status')->insert($row)->saveData();
            if (isset($row['id'])) {
                $this->reseedIdentity($this->addTablePrefix('order_item_status'));
            }
            $inserted = $this->fetchRow("SELECT id FROM $status WHERE cancelled = TRUE");
            $cancelledId = (int) $inserted['id'];
        }
        $this->table($marker)->insert(['dispatched_changed' => $changed, 'cancelled_id' => $cancelledId])->saveData();

        $this->tablePrefix('order_line_item')
            ->changeColumn('product_version_id', 'integer', ['null' => true])
            ->changeColumn('status_id', 'integer', ['null' => true])
            ->addLinkedColumn('delivery_speed_id', $this->addTablePrefix('delivery_speed'), 'id', ['null' => true], ['delete' => 'SET NULL'])
            ->update();
    }

    public function down(): void
    {
        $status = $this->getAdapter()->quoteTableName($this->addTablePrefix('order_item_status'));
        $lines = $this->getAdapter()->quoteTableName($this->addTablePrefix('order_line_item'));
        $marker = $this->getAdapter()->quoteTableName($this->addTablePrefix('cart_status_migration_state'));
        $state = $this->fetchRow("SELECT dispatched_changed, cancelled_id FROM $marker");
        $this->execute("UPDATE $status SET dispatched = FALSE WHERE id = 2 AND name = 'Dispatched' AND dispatched = TRUE AND EXISTS (SELECT 1 FROM $marker WHERE dispatched_changed = TRUE)");
        if ($state && $state['cancelled_id'] !== null) {
            $id = (int) $state['cancelled_id'];
            $this->execute("DELETE FROM $status WHERE id = $id AND name = 'Cancelled' AND cancelled = TRUE AND NOT EXISTS (SELECT 1 FROM $lines WHERE status_id = $id)");
        }
        $this->tablePrefix('order_line_item')->dropForeignKey('delivery_speed_id')->removeColumn('delivery_speed_id')->update();
        $this->execute("DROP TABLE $marker");
    }
}