<?php
namespace verbb\xero\migrations;

use craft\db\Migration;

class m261211_100000_subscription_payments extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        // Sending subscription payments is off by default, so upgraded organisations keep sending orders only.
        $columns = [
            'sendSubscriptionPayments' => $this->boolean()->defaultValue(false)->after('untaxedTaxType'),
            'subscriptionsEnabledDate' => $this->dateTime()->after('sendSubscriptionPayments'),
            'accountSubscriptions' => $this->string()->after('subscriptionsEnabledDate'),
            'subscriptionLineItemTax' => $this->string()->after('accountSubscriptions'),
            'subscriptionTaxType' => $this->string()->after('subscriptionLineItemTax'),
            'subscriptionPlanAccounts' => $this->text()->after('subscriptionTaxType'),
        ];

        foreach ($columns as $name => $type) {
            if (!$this->db->columnExists('{{%xero_organisations}}', $name)) {
                $this->addColumn('{{%xero_organisations}}', $name, $type);
            }
        }

        $install = new Install();
        $install->db = $this->db;
        $install->createSubscriptionTables();

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261211_100000_subscription_payments cannot be reverted.\n";

        return false;
    }
}
