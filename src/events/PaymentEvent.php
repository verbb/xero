<?php
namespace verbb\xero\events;

use verbb\xero\models\Organisation;

use craft\commerce\elements\Order;

use yii\base\Event;

class PaymentEvent extends Event
{
    // Properties
    // =========================================================================

    public Organisation $organisation;
    public Order $order;
    public array $payment = [];

}
