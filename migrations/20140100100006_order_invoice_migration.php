<?php
declare(strict_types=1);

use Pantono\Database\Migration\Base\BasePantonoMigration;

final class OrderInvoiceMigration extends BasePantonoMigration
{
    public function change(): void
    {
        $this->tablePrefix('order_invoice')
            ->addLinkedColumn('order_id', $this->addTablePrefix('order'), 'id')
            ->addLinkedColumn('file_id', $this->addTablePrefix('stored_files'), 'id')
            ->addLinkedColumn('company_id', $this->addTablePrefix('company'), 'id', ['null' => true])
            ->addColumn('date', 'datetime')
            ->addColumn('invoice_ref', 'string')
            ->create();

        $this->tablePrefix('order_invoice_item')
            ->addLinkedColumn('invoice_id', $this->addTablePrefix('order_invoice'), 'id')
            ->addColumn('description', 'string')
            ->addColumn('quantity', 'integer')
            ->addColumn('line_price', 'integer')
            ->create();
    }
}
