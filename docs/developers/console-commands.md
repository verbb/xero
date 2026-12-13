# Console Commands

Xero includes console commands you can run from your Craft project’s directory.

## Orders

::: reference
### `commerce-xero/orders/send`

Sends a Commerce order to every enabled Xero organisation straight away, the same as clicking **Send to Xero** when editing the order. Use it to send an order again after fixing a sync error. If the order can’t be sent, the command shows the reason and exits with an error. The order must be enabled, completed and paid, and its payment gateway mustn’t be excluded in the plugin settings. Otherwise the command reports that it can’t find an eligible order and exits with an error.

| Option | Description | Default |
| --- | --- | --- |
| `--order-id` | The ID of the order to send. Required. | |

```shell
php craft commerce-xero/orders/send --order-id=123
```
:::

## Subscriptions

::: reference
### `commerce-xero/subscriptions/send`

Sends a Commerce subscription payment straight away to every organisation sending [subscription payments](../feature-tour/subscriptions.md), the same as clicking **Send to Xero** or **Retry** in the subscription’s Xero panel. Sending resumes where any earlier attempt stopped, and organisations that have already received the payment are skipped. If Xero’s rate limit is reached, the rest is queued to send once Xero allows it. The command reports each organisation that failed and exits with an error.

| Option | Description | Default |
| --- | --- | --- |
| `--payment-id` | The ID of the payment to send, as shown in the subscription’s Xero panel. Required. | |

```shell
php craft commerce-xero/subscriptions/send --payment-id=42
```
:::

::: reference
### `commerce-xero/subscriptions/reconcile`

Checks subscriptions for paid payments that haven’t been sent to Xero yet, and queues them to send. This includes payments still Pending an hour after they were last tried, such as when their queue job was removed, and Failed payments, which are retried up to 5 times in all. Run it after the queue has been stopped, or daily from cron to catch anything missed. Payments that were already sent are skipped, so it’s safe to run as often as you like. Free trials, failed charges and subscriptions billed through an excluded gateway are never sent.

A subscription that can’t be checked, such as one billed through a gateway that has since been removed, is reported and skipped, and the command exits with an error once it has checked the rest.

| Option | Description | Default |
| --- | --- | --- |
| `--subscription-id` | Check only the subscription with this ID. | |
| `--since` | Check payments made on or after this date, such as `2026-07-01`, including payments from before an organisation turned on sending. Check those payments aren’t already in Xero first. | The date each organisation turned on sending |
| `--refresh` | Ask the gateway for each subscription’s payment history first, to find payments Commerce never recorded. This makes a request to the gateway for every subscription, so it’s slower. | `false` |

```shell
php craft commerce-xero/subscriptions/reconcile
php craft commerce-xero/subscriptions/reconcile --subscription-id=123 --refresh
php craft commerce-xero/subscriptions/reconcile --since=2026-07-01
```
:::
