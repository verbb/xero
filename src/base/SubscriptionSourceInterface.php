<?php
namespace verbb\xero\base;

use verbb\xero\models\SubscriptionPayment;

use DateTime;

use craft\commerce\elements\Subscription;
use craft\commerce\models\subscriptions\SubscriptionPayment as CommerceSubscriptionPayment;

/**
 * Turns a payment reported by a subscription gateway into a gateway-neutral payment that can be sent to Xero.
 */
interface SubscriptionSourceInterface
{
    // Public Methods
    // =========================================================================

    public function supportsPayment(Subscription $subscription, CommerceSubscriptionPayment $payment): bool;
    public function getHandle(): string;
    public function createPayment(Subscription $subscription, CommerceSubscriptionPayment $payment, ?DateTime $paidUntil = null): SubscriptionPayment;
}
