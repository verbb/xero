# Usage
You'll need to have a Xero account and create an OAuth 2.0 Xero App. You can view Xero's [getting started guide](https://developer.xero.com/documentation/getting-started/getting-started-guide) for details on this.

Once your Xero app has been created, enter the Client ID and Secret from your Xero app in Xero's plugin settings.

## Connecting an Organisation
Navigate to **Organisations** to create an Organisation, and save it. Click the **Connect** button, and proceed to authorise with Xero, selecting the organisation you wish to link in Xero.

Create multiple organisations as required, every enabled organisation will be used to send data to.

### Reconnecting Older Organisations
Xero retires its broad `accounting.transactions` permission in September 2027. Organisations connected with that permission keep working until then, but you'll need to reconnect each one before that date so it's granted Xero's newer `accounting.invoices` and `accounting.payments` permissions. Edit the organisation, click **Disconnect**, then click **Connect** and authorise with Xero again. Your account and tax rate mappings are kept.

## Organisation Settings
Once an organisation is connected the plugin allows you to map your Chart of Accounts (Account Codes) including:

- Sales Revenue
- Accounts Receivable
- Shipping/Delivery
- Rounding

![Mapping Commerce totals to Xero accounts](../../screenshots/account-mappings.png)

### Tax Rates
By default, product lines use the Xero account's default tax rate when **Line Item Tax** is Exclusive, and are sent with no tax when it's Inclusive. Shipping and discount lines are sent with no tax either way. If your store charges different rates on different products, such as standard-rated and zero-rated goods, map each Commerce tax rate to a Xero tax rate under **Tax Rates** in the organisation's settings. Each product and shipping line is then sent with the Xero tax rate that matches the tax Commerce charged on it, along with Commerce's tax amount, so the invoice total in Xero matches the order.

Use **Untaxed Items** to choose the Xero tax rate for line items and shipping that Commerce charged no tax on, such as a zero-rated or exempt rate.

A few things to keep in mind:

- Set **Line Item Tax** to match your Commerce tax rates. Use Inclusive when your tax rates are included in the price, and Exclusive when tax is added on top.
- Shipping is sent as a single line, and takes the Xero tax rate of the Commerce tax rates charged on shipping.
- Tax rates charged on the whole order are spread across the taxable line items, instead of being sent as a separate Additional Fees line.
- Xero allows one tax rate per invoice line. If a line has several Commerce tax rates that map to different Xero tax rates, or any of its rates aren't mapped, that line uses the account's default tax rate (or no tax when **Line Item Tax** is Inclusive). Shipping is sent with no tax in the same situation.
- Discounts taken off the whole order are always sent as their own line with no tax.

## Customers
Each order is sent to the Xero contact with the same email address as the customer. When there isn't one yet, a new contact is created with the order's billing address as its postal address and its shipping address as its street address. Existing contacts aren't changed, so any details you edit in Xero are kept. To change the contact details sent to Xero, use the [`beforeCreateContact`](../developers/events.md#the-beforecreatecontact-event) event.

## Sending Orders
By default, all fully paid orders will be pushed into the Craft Queue with a delay of 30 seconds, after which the invoice will be sent to Xero.

You can exclude orders paid with specific payment gateways via **Settings → Excluded Gateways**, or by setting `excludedGateways` in your [config file](../get-started/configuration.md). For more custom filtering, use the [`beforeSendOrder`](../developers/events.md#the-beforesendorder-event) event.

You can also send existing orders to Xero when editing an order, and clicking the **Send to Xero** button.

## Subscription Payments
Commerce subscription payments can be sent to Xero too, as an invoice and payment for each paid charge. They're turned on separately for each organisation. See [Subscriptions](subscriptions.md) for how to set them up and what's sent.

## Check an Invoice

Connect the intended organisation and finish the account-code mappings before sending an order. Use a test order whose totals you can recognise, then send it from the order screen or let a fully paid order trigger the queued job. Allow for the delay and ensure Craft's queue is running.

In Xero, find the resulting invoice and compare its customer, line items, shipping, tax and total with the Commerce order. Check every enabled organisation: each receives data, so enabling several organisations does not choose one automatically.

If an invoice is missing, go to **Utilities → Queue Manager**. When an order can’t be sent, its **Send Order to Xero** job fails with the organisation’s name and Xero’s reason, such as an account code that isn’t valid. The full response is also in Craft’s logs. Orders are sent to one organisation at a time, and the first error stops the order being sent to the remaining organisations.

After you fix the cause, retry the job, or click **Send to Xero** on the order. The order is sent to every enabled organisation again. Organisations that already have its invoice are matched by the invoice number, so they don’t get a second invoice or payment. An invoice that’s already paid in Xero is left as it is, so later changes to the order aren’t added to it.

Payments are only recorded on approved invoices, so when **Invoices Status** isn’t Authorised, the invoice is sent without its payment.
