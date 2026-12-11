<?php
namespace verbb\xero\events;

use verbb\xero\models\Organisation;
use verbb\xero\models\SubscriptionPayment;
use verbb\xero\models\SubscriptionPaymentOrganisation;

use craft\events\CancelableEvent;

use craft\commerce\elements\Subscription;

class SendSubscriptionPaymentEvent extends CancelableEvent
{
    // Properties
    // =========================================================================

    public Organisation $organisation;
    public Subscription $subscription;
    public SubscriptionPayment $subscriptionPayment;
    public SubscriptionPaymentOrganisation $sendStatus;

}
