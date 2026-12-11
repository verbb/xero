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
