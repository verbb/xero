<?php
namespace verbb\xero\migrations;

use craft\db\Migration;

class m261211_000000_tax_type_mapping extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        if (!$this->db->columnExists('{{%xero_organisations}}', 'taxTypeMapping')) {
            $this->addColumn('{{%xero_organisations}}', 'taxTypeMapping', $this->text()->after('accountInvoiceStatus'));
        }

        if (!$this->db->columnExists('{{%xero_organisations}}', 'untaxedTaxType')) {
            $this->addColumn('{{%xero_organisations}}', 'untaxedTaxType', $this->string()->after('taxTypeMapping'));
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261211_000000_tax_type_mapping cannot be reverted.\n";

        return false;
    }
}
