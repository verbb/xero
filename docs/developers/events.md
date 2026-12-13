# Events

Xero provides events for extending its functionality. Modules and plugins can register event listeners, typically in their `init()` methods, to change Xero’s behaviour.

## Order Events

### The `beforeSendOrder` Event
The event that is triggered before an order is sent to Xero. Event handlers can prevent the order from being sent by setting `$event->isValid` to `false`.

```php
use verbb\xero\events\OrderEvent;
use verbb\xero\services\Service;

use yii\base\Event;

Event::on(Service::class, Service::EVENT_BEFORE_SEND_ORDER, function(OrderEvent $event) {
    $order = $event->order;

    // Prevent this order from being sent to Xero
    $event->isValid = false;
});
```

### The `afterSendOrder` Event
The event that is triggered after an order has been successfully sent to Xero.

```php
use verbb\xero\events\OrderEvent;
use verbb\xero\services\Service;

use yii\base\Event;

Event::on(Service::class, Service::EVENT_AFTER_SEND_ORDER, function(OrderEvent $event) {
    $order = $event->order;
    // ...
});
```

## Xero Data Events

### The `beforeCreateContact` Event
The event that is triggered before a new contact is created in Xero, when no contact with the order’s email exists yet. Event handlers can change the contact data sent to Xero, including the billing and shipping addresses.

```php
use verbb\xero\events\ContactEvent;
use verbb\xero\services\Service;

use yii\base\Event;

Event::on(Service::class, Service::EVENT_BEFORE_CREATE_CONTACT, function(ContactEvent $event) {
    $order = $event->order;
    $organisation = $event->organisation;

    // Give the contact an account number in Xero
    $event->contact['AccountNumber'] = 'WEB-' . $order->customerId;
});
```

### The `beforeCreateInvoice` Event
The event that is triggered before an invoice is created in Xero. Event handlers can change the invoice data sent to Xero, such as its line items or reference.

If you change `InvoiceNumber`, use the same number each time the order is sent. An order that’s sent again is matched to its invoice by this number, so removing it or changing it between attempts can create a second invoice.

```php
use verbb\xero\events\InvoiceEvent;
use verbb\xero\services\Service;

use yii\base\Event;

Event::on(Service::class, Service::EVENT_BEFORE_CREATE_INVOICE, function(InvoiceEvent $event) {
    $order = $event->order;
    $organisation = $event->organisation;

    // Show the order's reference on the invoice
    $event->invoice['Reference'] = $order->reference;
});
```

### The `beforeCreatePayment` Event
The event that is triggered before a payment is created in Xero. Event handlers can change the payment data sent to Xero.

```php
use verbb\xero\events\PaymentEvent;
use verbb\xero\services\Service;

use yii\base\Event;

Event::on(Service::class, Service::EVENT_BEFORE_CREATE_PAYMENT, function(PaymentEvent $event) {
    $order = $event->order;
    $organisation = $event->organisation;

    // Use the order's reference for the payment
    $event->payment['Reference'] = $order->reference;
});
```

## Subscription Events

Subscription payments have their own events, separate from the order events above. Each one is triggered once for every organisation a payment is sent to. `$event->subscriptionPayment` is the plugin's record of the payment, holding its amount, currency, date and invoice number.

### The `beforeSendSubscriptionPayment` Event
The event that is triggered before a subscription payment is sent to a Xero organisation. Event handlers can prevent the payment being sent to that organisation by setting `$event->isValid` to `false`. The payment is then marked Skipped for that organisation, and other organisations still receive it. If a handler throws an exception, the payment is marked Failed for that organisation with the exception’s message, and other organisations still receive it.

```php
use verbb\xero\events\SendSubscriptionPaymentEvent;
use verbb\xero\services\SubscriptionPayments;

use yii\base\Event;

Event::on(SubscriptionPayments::class, SubscriptionPayments::EVENT_BEFORE_SEND_SUBSCRIPTION_PAYMENT, function(SendSubscriptionPaymentEvent $event) {
    $subscription = $event->subscription;
    $organisation = $event->organisation;

    // Don't send payments for the staff plan to Xero
    if ($subscription->getPlan()?->handle === 'staff') {
        $event->isValid = false;
    }
});
```

### The `afterSendSubscriptionPayment` Event
The event that is triggered after a subscription payment has been sent to a Xero organisation. `$event->sendStatus` holds the IDs of the contact, invoice and payment created in Xero. An exception thrown by a handler is logged, and the payment stays Sent.

```php
use verbb\xero\events\SendSubscriptionPaymentEvent;
use verbb\xero\services\SubscriptionPayments;

use yii\base\Event;

Event::on(SubscriptionPayments::class, SubscriptionPayments::EVENT_AFTER_SEND_SUBSCRIPTION_PAYMENT, function(SendSubscriptionPaymentEvent $event) {
    $subscriptionPayment = $event->subscriptionPayment;
    $xeroInvoiceId = $event->sendStatus->xeroInvoiceId;
    // ...
});
```

### The `beforeCreateSubscriptionContact` Event
The event that is triggered before a new contact is created in Xero for a subscriber, when no contact with their email exists yet. Event handlers can change the contact data sent to Xero.

```php
use verbb\xero\events\SubscriptionContactEvent;
use verbb\xero\services\SubscriptionPayments;

use yii\base\Event;

Event::on(SubscriptionPayments::class, SubscriptionPayments::EVENT_BEFORE_CREATE_SUBSCRIPTION_CONTACT, function(SubscriptionContactEvent $event) {
    $subscription = $event->subscription;

    // Give the contact an account number in Xero
    $event->contact['AccountNumber'] = 'MEMBER-' . $subscription->userId;
});
```

### The `beforeCreateSubscriptionInvoice` Event
The event that is triggered before an invoice is created in Xero for a subscription payment. Event handlers can change the invoice data sent to Xero, such as its line items or reference.

```php
use verbb\xero\events\SubscriptionInvoiceEvent;
use verbb\xero\services\SubscriptionPayments;

use yii\base\Event;

Event::on(SubscriptionPayments::class, SubscriptionPayments::EVENT_BEFORE_CREATE_SUBSCRIPTION_INVOICE, function(SubscriptionInvoiceEvent $event) {
    $subscription = $event->subscription;

    // Show the plan's name as the invoice reference
    $event->invoice['Reference'] = $subscription->getPlanName();
});
```

### The `beforeCreateSubscriptionPayment` Event
The event that is triggered before a payment is created in Xero for a subscription payment. Event handlers can change the payment data sent to Xero.

```php
use verbb\xero\events\SubscriptionPaymentEvent;
use verbb\xero\services\SubscriptionPayments;

use yii\base\Event;

Event::on(SubscriptionPayments::class, SubscriptionPayments::EVENT_BEFORE_CREATE_SUBSCRIPTION_PAYMENT, function(SubscriptionPaymentEvent $event) {
    $subscription = $event->subscription;

    // Use the subscription's reference for the payment
    $event->payment['Reference'] = $subscription->reference;
});
```

## Organisation Events

### The `beforeSaveOrganisation` Event
The event that is triggered before a organisation is saved.

```php
use verbb\xero\events\OrganisationEvent;
use verbb\xero\services\Organisations;

use yii\base\Event;

Event::on(Organisations::class, Organisations::EVENT_BEFORE_SAVE_ORGANISATION, function(OrganisationEvent $event) {
    $organisation = $event->organisation;
    $isNew = $event->isNew;
    // ...
});
```

### The `afterSaveOrganisation` Event
The event that is triggered after a organisation is saved.

```php
use verbb\xero\events\OrganisationEvent;
use verbb\xero\services\Organisations;

use yii\base\Event;

Event::on(Organisations::class, Organisations::EVENT_AFTER_SAVE_ORGANISATION, function(OrganisationEvent $event) {
    $organisation = $event->organisation;
    $isNew = $event->isNew;
    // ...
});
```

### The `beforeDeleteOrganisation` Event
The event that is triggered before a organisation is deleted.

```php
use verbb\xero\events\OrganisationEvent;
use verbb\xero\services\Organisations;

use yii\base\Event;

Event::on(Organisations::class, Organisations::EVENT_BEFORE_DELETE_ORGANISATION, function(OrganisationEvent $event) {
    $organisation = $event->organisation;
    // ...
});
```

### The `afterDeleteOrganisation` Event
The event that is triggered after a organisation is deleted.

```php
use verbb\xero\events\OrganisationEvent;
use verbb\xero\services\Organisations;

use yii\base\Event;

Event::on(Organisations::class, Organisations::EVENT_AFTER_DELETE_ORGANISATION, function(OrganisationEvent $event) {
    $organisation = $event->organisation;
    // ...
});
```
