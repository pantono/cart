<?php
declare(strict_types=1);

use Pantono\Database\Migration\Base\BasePantonoMigration;

final class StockAndCartUniquenessMigration extends BasePantonoMigration
{
    public function up(): void
    {
        $reservations = $this->getAdapter()->quoteTableName($this->addTablePrefix('cart_stock_reservation'));
        $seen = [];
        foreach ($this->fetchAll("SELECT id, cart_id, product_id FROM $reservations ORDER BY date_reserved DESC, id DESC") as $row) {
            $key = $row['cart_id'] . ':' . $row['product_id'];
            if (isset($seen[$key])) {
                $id = (int) $row['id'];
                $this->execute("DELETE FROM $reservations WHERE id = $id");
            }
            $seen[$key] = true;
        }
        $this->tablePrefix('cart_stock_reservation')->addIndex(['cart_id', 'product_id'], ['unique' => true])->addIndex('product_id')->update();
        $this->tablePrefix('order_line_item')
            ->addColumn('restocked_quantity', 'integer', ['null' => true, 'default' => 0])
            ->addColumn('deducted_stock_quantity', 'integer', ['null' => true, 'default' => 0])->update();

        $cart = $this->getAdapter()->quoteTableName($this->addTablePrefix('cart'));
        $seen = [];
        foreach ($this->fetchAll("SELECT id, order_id FROM $cart WHERE order_id IS NOT NULL ORDER BY date_created ASC, id ASC") as $row) {
            $orderId = (int) $row['order_id'];
            if (isset($seen[$orderId])) {
                $id = (int) $row['id'];
                $this->execute("UPDATE $cart SET order_id = NULL WHERE id = $id AND order_id = $orderId");
                echo "Unlinked duplicate cart $id from order $orderId\n";
            }
            $seen[$orderId] = true;
        }
        $this->tablePrefix('cart')->addIndex('order_id', ['unique' => true])->update();
    }

    public function down(): void
    {
        $this->tablePrefix('cart')->removeIndex(['order_id'])->update();
        $this->tablePrefix('order_line_item')->removeColumn('deducted_stock_quantity')->removeColumn('restocked_quantity')->update();
        $this->tablePrefix('cart_stock_reservation')->removeIndex(['cart_id', 'product_id'])->removeIndex(['product_id'])->update();
    }
}