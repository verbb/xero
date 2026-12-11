<?php
namespace verbb\xero\migrations;

use verbb\xero\Xero;

use Craft;
use craft\db\Migration;

use verbb\auth\Auth;

class Install extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        // Ensure that the Auth module kicks off setting up tables
        Auth::getInstance()->migrator->up();

        $this->createTables();

        // Fresh installs start with empty tracking tables, even when an earlier install left them behind.
        $this->archiveTableIfExists('{{%xero_subscription_payment_organisations}}');
        $this->archiveTableIfExists('{{%xero_subscription_payments}}');
        $this->createSubscriptionTables();

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTables();

        // Delete all tokens for this plugin
        Auth::getInstance()->getTokens()->deleteTokensByOwner('commerce-xero');

        return true;
    }

    public function createTables(): void
    {
        $this->archiveTableIfExists('{{%xero_organisations}}');
        $this->createTable('{{%xero_organisations}}', [
            'id' => $this->primaryKey(),
            'enabled' => $this->boolean(),
            'createPayments' => $this->boolean(),
            'updateInventory' => $this->boolean(),
            'accountSales' => $this->string(),
            'accountReceivable' => $this->string(),
            'accountShipping' => $this->string(),
            'accountRounding' => $this->string(),
            'accountDiscounts' => $this->string(),
            'accountAdditionalFees' => $this->string(),
            'accountLineItemTax' => $this->string(),
            'accountInvoiceStatus' => $this->string(),
            'taxTypeMapping' => $this->text(),
            'untaxedTaxType' => $this->string(),
            'sendSubscriptionPayments' => $this->boolean()->defaultValue(false),
            'subscriptionsEnabledDate' => $this->dateTime(),
            'accountSubscriptions' => $this->string(),
            'subscriptionLineItemTax' => $this->string(),
            'subscriptionTaxType' => $this->string(),
            'subscriptionPlanAccounts' => $this->text(),
            'sortOrder' => $this->smallInteger()->unsigned(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
    }

    /**
     * Creates the tables that track subscription payments sent to Xero. The migration that added them calls this too.
     */
    public function createSubscriptionTables(): void
    {
        if (!$this->db->tableExists('{{%xero_subscription_payments}}')) {
            // One row per subscription charge. The unique key stops repeated webhooks, reconcile runs and manual sends
            // from tracking the same charge twice.
            $this->createTable('{{%xero_subscription_payments}}', [
                'id' => $this->primaryKey(),
                'subscriptionId' => $this->integer()->notNull(),
                'gatewayId' => $this->integer(),
                'paymentKey' => $this->string()->notNull(),
                'source' => $this->string(),
                'reference' => $this->string(),
                'invoiceNumber' => $this->string(),
                'amount' => $this->decimal(14, 4)->notNull()->defaultValue(0),
                'amountPaid' => $this->decimal(14, 4)->notNull()->defaultValue(0),
                'currency' => $this->string(3),
                'paymentDate' => $this->dateTime(),
                'refundedAmount' => $this->decimal(14, 4),
                'data' => $this->text(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);

            $this->createIndex(null, '{{%xero_subscription_payments}}', ['subscriptionId', 'paymentKey'], true);
            $this->createIndex(null, '{{%xero_subscription_payments}}', ['reference'], false);
            $this->addForeignKey(null, '{{%xero_subscription_payments}}', ['subscriptionId'], '{{%commerce_subscriptions}}', ['id'], 'CASCADE', null);
        }

        if (!$this->db->tableExists('{{%xero_subscription_payment_organisations}}')) {
            // One row per charge and organisation, holding each Xero ID as soon as it's created so retries resume.
            $this->createTable('{{%xero_subscription_payment_organisations}}', [
                'id' => $this->primaryKey(),
                'subscriptionPaymentId' => $this->integer()->notNull(),
                'organisationId' => $this->integer()->notNull(),
                'status' => $this->string()->notNull()->defaultValue('pending'),
                'xeroContactId' => $this->string(),
                'xeroInvoiceId' => $this->string(),
                'xeroInvoiceNumber' => $this->string(),
                'xeroPaymentId' => $this->string(),
                'xeroCreditNoteId' => $this->string(),
                'error' => $this->text(),
                'attempts' => $this->smallInteger()->unsigned()->notNull()->defaultValue(0),
                'dateSent' => $this->dateTime(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);

            $this->createIndex(null, '{{%xero_subscription_payment_organisations}}', ['subscriptionPaymentId', 'organisationId'], true);
            $this->createIndex(null, '{{%xero_subscription_payment_organisations}}', ['status'], false);
            $this->addForeignKey(null, '{{%xero_subscription_payment_organisations}}', ['subscriptionPaymentId'], '{{%xero_subscription_payments}}', ['id'], 'CASCADE', null);
            $this->addForeignKey(null, '{{%xero_subscription_payment_organisations}}', ['organisationId'], '{{%xero_organisations}}', ['id'], 'CASCADE', null);
        }
    }

    public function dropTables(): void
    {
        $this->dropTableIfExists('{{%xero_subscription_payment_organisations}}');
        $this->dropTableIfExists('{{%xero_subscription_payments}}');
        $this->dropTableIfExists('{{%xero_organisations}}');
    }
}
