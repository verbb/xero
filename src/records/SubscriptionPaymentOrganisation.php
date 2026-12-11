<?php
namespace verbb\xero\records;

use craft\db\ActiveRecord;

class SubscriptionPaymentOrganisation extends ActiveRecord
{
    // Public Methods
    // =========================================================================

    public static function tableName(): string
    {
        return '{{%xero_subscription_payment_organisations}}';
    }
}
