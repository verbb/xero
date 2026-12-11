# Subscriptions

If you sell memberships or other recurring plans with Craft Commerce subscriptions, Xero can record each paid charge in your accounts. Every time a subscriber is charged, the plugin creates a sales invoice in Xero for that billing period and records the payment against it, so subscription revenue appears in Xero next to your orders.

Subscription payments are sent separately from orders. Commerce doesn't create an order when it charges a subscription, so the plugin listens for the payment itself and sends it to each organisation that has subscription payments turned on.

## Check How Payments Reach Xero Today

Before you turn this on, check whether your subscription payments already reach Xero another way. If you use the Stripe bank feed, the Stripe app for Xero or another integration that creates invoices for Stripe charges, sending them from Craft as well will count the same revenue twice. In that case, leave subscription payments off, or turn off the other integration's invoicing first.

## Turn On Subscription Payments

Subscription payments are set up on each organisation, under **Xero → Organisations**. Edit a connected organisation, scroll to **Subscriptions** and turn on **Send Subscription Payments**. Then choose the following.

- **Subscription Sales** is the Xero account subscription revenue is recorded against. It's required, and can be the same account you use for **Sales Revenue** or a separate one if you report subscription income on its own.
- **Subscription Line Item Tax** sets whether invoice lines include tax. The next section explains which to choose.
- **Subscription Tax Rate** is the Xero tax rate applied to each invoice line, such as GST on Income. Leave it blank to use the account's default tax rate in Xero.
- **Plan Accounts** lets a plan use a different sales account. For example, a site with Monthly and Annual plans could record annual memberships against an income-in-advance account. Plans left blank use **Subscription Sales**.

The organisation must also be enabled, like it must be for orders. Subscription invoices use the organisation's **Invoices Status**, and payments use its **Accounts Receivable** account and **Create Payments?** setting, the same as orders. Discounts are recorded against the **Discounts** account when you've chosen one.

Payments are sent from the moment you turn sending on. Earlier payments aren't sent automatically, so turning this on for an established store doesn't flood Xero with old invoices. The organisation page shows the date sending started, and you can send older payments with the [`reconcile` command](#catch-missed-payments).

Payment gateways listed in **Settings → Excluded Gateways** apply to subscriptions too, so subscriptions billed through an excluded gateway are never sent.

## What Each Invoice Contains

Each paid charge becomes one Xero invoice for the subscriber.

The invoice is sent to the Xero contact with the subscriber's email address. When there isn't one, a new contact is created with the subscriber's name and their primary billing and shipping addresses from Commerce. If the subscriber has no saved addresses and the charge came through Stripe, the addresses Stripe holds for the customer are used. Existing contacts aren't changed.

For subscriptions billed through Commerce's Stripe gateway, the invoice uses Stripe's own invoice number, such as `1A2B3C4D-0007`, so you can match the two systems at a glance. Its lines mirror the Stripe invoice, including proration lines when a subscriber changes plan part way through a period. For other gateways, the invoice number is `SUB-` followed by a number, and the invoice has one line for the plan, with the billing period it covers when the gateway reports one, such as “Gold Membership subscription (1 Dec 2026 to 1 Jan 2027)”.

The invoice date and due date are the date of the charge, and the invoice reference is the subscription's reference in Commerce. When **Create Payments?** is on and the invoice status is Authorised, a payment for the amount charged is recorded on the charge date, using the gateway's charge reference. Xero only accepts payments on Authorised invoices, so Draft and Submitted invoices are sent without one.

Coupons and other discounts on a Stripe invoice are taken off each line and recorded as a single Discount line, the same way orders show discounts.

## Choose the Line Item Tax

Your choice of **Subscription Line Item Tax** decides how Xero reads each line's amount.

Use Inclusive when your plan prices include tax, such as an Australian plan priced at $33 including GST. Xero works out the tax inside each line, so the invoice total matches the amount the subscriber paid. Inclusive is also the right choice when your gateway doesn't calculate tax at all, because the plan price is then the whole amount charged.

Use Exclusive when tax is added on top of your plan prices, such as when Stripe Tax adds sales tax at checkout. Each line is sent without tax and Xero adds it. A payment whose gateway didn't report tax is sent as Inclusive instead, because the amount charged is the whole price and Xero would otherwise add tax on top of it.

Use No tax when you don't account for tax on subscriptions. Lines are sent at the full amount charged, with no tax rate.

When Stripe calculated tax on a charge, the plugin sends Stripe's tax amount with each line as well, so the tax in Xero matches Stripe to the cent rather than being recalculated by Xero.

## Trials, Failed Charges, Refunds and Cancellations

Only money that was actually collected is sent. A free trial creates a $0 invoice in Stripe, which isn't sent to Xero. A charge that fails isn't sent either, but if the gateway retries it and it succeeds, that successful payment is sent as normal.

When a customer has a credit balance in Stripe, part of an invoice can be paid from that credit. The Xero invoice is still created for the full amount, and the payment records only what was charged, so the invoice shows as part paid.

Refunds aren't sent to Xero. When Stripe tells your site about a refunded charge, the subscription's Xero panel shows the refunded amount so you can find it. Record a credit note for it in Xero yourself. This relies on your Stripe webhook sending `charge.refunded` events.

Cancelling a subscription sends nothing to Xero. Invoices for periods that were already paid stay in Xero, and no further invoices are created once Commerce stops charging the subscription.

## Check What's Been Sent

When you view a subscription in Commerce, under **Commerce → Subscriptions**, a **Xero** panel lists each of its payments and what happened to them in each organisation. A payment shows Sent with a link to its invoice in Xero, Pending while it waits in the queue, Failed with Xero's error message, or Skipped when an organisation isn't taking it. Each payment also shows its ID, which you'll need for the [`send` command](../developers/console-commands.md#commerce-xero-subscriptions-send).

The panel is shown to users who can access the Xero plugin and manage subscriptions in Commerce.

Click **Send to Xero** next to a payment to send it to every organisation that hasn't received it, including organisations that turned on sending after the payment was made. After you fix the cause of a failure, such as an archived account code, click **Retry**. Sending picks up where the last attempt stopped, so a contact or invoice that was already created isn't created again.

## How Sending Works

Payments are sent through Craft's queue, a few seconds after the gateway reports them, so make sure your queue is running. If Xero's rate limit is reached, the job waits for as long as Xero asks and tries again, and the payment stays Pending in the meantime.

If an invoice with the same number already exists in Xero, for example because Xero created it but the response never arrived, the plugin uses that invoice instead of creating another one.

To change the contact, invoice or payment sent for a subscription, or to stop some payments being sent, use the [subscription events](../developers/events.md#subscription-events).

## Catch Missed Payments

Gateways sometimes report a payment before Commerce has finished saving a new subscription, and Commerce drops that payment. To catch this, the plugin checks each new subscription's payment history with the gateway five minutes after it starts, and sends anything that was missed.

For anything else that slips through, such as payments made while the queue was stopped, run the `reconcile` command from your Craft project's directory. It checks every subscription's payments and queues any that haven't been sent yet. It also queues payments still Pending an hour after they were last tried, and retries Failed payments up to 5 times in all. After that, fix the cause and click **Retry** in the subscription's Xero panel. Running it again is safe, because payments that were already sent are skipped.

```shell
php craft commerce-xero/subscriptions/reconcile
```

You can run it daily with cron. This example runs it at 3am.

```shell
0 3 * * * cd /path/to/project && php craft commerce-xero/subscriptions/reconcile
```

To send payments from before an organisation turned on sending, pass `--since` with the earliest date you want. Check those payments aren't already in Xero first.

```shell
php craft commerce-xero/subscriptions/reconcile --since=2026-07-01
```

The [Console Commands](../developers/console-commands.md#subscriptions) page lists every option.
