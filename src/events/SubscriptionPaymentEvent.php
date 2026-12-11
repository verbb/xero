<?php
namespace verbb\xero\events;

use verbb\xero\models\Organisation;
use verbb\xero\models\SubscriptionPayment;

use yii\base\Event;

use craft\commerce\elements\Subscription;

class SubscriptionPaymentEvent extends Event
{
    // Properties
    // =========================================================================

    public Organisation $organisation;
    public Subscription $subscription;
    public SubscriptionPayment $subscriptionPayment;
    public array $payment = [];

}
