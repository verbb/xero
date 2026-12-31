# Changelog

## Unreleased

### Fixed
- Fixed waiting Xero jobs stopping the rest of Craft’s queue while Xero is disabled. Those jobs now fail instead, and can be retried from the queue manager once Xero is enabled again.
- Fixed code that’s deprecated in PHP 8.4 and later.

## 3.3.1 - 2026-12-28

### Changed
- Updated the minimum Auth requirement to `2.2.1`.
- Updated Plugin Kit to 2.6.2 and the frontend build toolchain to Vite 8.4.6.

### Fixed
- Fixed order invoices totalling more than the order when **Line Item Tax** is Inclusive and tax rates are mapped, because Xero added the included tax again.
- Fixed connecting an organisation using one you connected to Xero earlier, instead of the one you selected.

## 3.3.0 - 2026-12-19

### Changed
- The `commerce-xero/orders/send` command now shows why an order couldn’t be sent.
- Updating now adds Auth’s new index to its token table, so finding a connected account’s token stays fast on sites with many stored tokens.
- Update the minimum Auth requirement to `2.2.0`.

### Fixed
- Fixed orders that couldn’t be sent to Xero showing as completed in the queue. The job now fails with Xero’s reason, so the order can be retried.
- Fixed sending an order again stopping at an organisation that already has its paid invoice, instead of continuing to the remaining organisations.
- Fixed free orders, and orders sent as Draft or Submitted invoices, being treated as failed after their invoice was sent.

## 3.2.1 - 2026-12-11

### Fixed
- Fixed the `commerce-xero/subscriptions/reconcile` command stopping at the first subscription it couldn’t check, such as one billed through a gateway that was removed.
- Fixed the `commerce-xero/subscriptions/reconcile` command not sending subscription payments again when their send stalled or failed.
- Fixed subscription payments being sent with tax added on top of the amount charged, when an organisation uses Exclusive line item tax and the gateway doesn’t report tax.
- Fixed a subscription payment taking over another charge’s Xero invoice when that invoice has the same number.
- Fixed an error in a `beforeSendSubscriptionPayment` event handler stopping a subscription payment being sent to other organisations.
- Fixed an error in an `afterSendSubscriptionPayment` event handler marking a sent subscription payment as failed.
- Fixed archived subscription plans not being listed under Plan Accounts, and saving an organisation clearing their sales accounts.
- Fixed saving an organisation that isn’t connected clearing its account mappings and payment settings.
- Fixed single-line Stripe subscription invoices showing the previous billing period.
- Fixed the `commerce-xero/subscriptions/send` command reporting a payment as sent when nothing was sent.
- Fixed an XSS vulnerability.

## 3.2.0 - 2026-12-11

### Added
- Added support for sending Commerce subscription payments to Xero. Each paid charge is sent as an invoice and payment, using the Stripe invoice’s number, lines and tax for subscriptions billed through Stripe. Turn on **Send Subscription Payments** in an organisation’s settings to start. ([#2](https://github.com/verbb/xero/issues/2))
- Added a Xero panel to Commerce’s subscription page, showing whether each payment was sent to Xero, with buttons to send or retry it.
- Added the `commerce-xero/subscriptions/send` and `commerce-xero/subscriptions/reconcile` console commands.
- Added the `beforeSendSubscriptionPayment`, `afterSendSubscriptionPayment`, `beforeCreateSubscriptionContact`, `beforeCreateSubscriptionInvoice` and `beforeCreateSubscriptionPayment` events.
- Added **Tax Rates** and **Untaxed Items** organisation settings, to map Commerce tax rates to Xero tax rates so each invoice line is sent with the tax Commerce charged on it. ([#8](https://github.com/verbb/xero/issues/8))
- Added the order’s billing and shipping addresses to new Xero contacts. ([#7](https://github.com/verbb/xero/issues/7))
- Added the `beforeCreateContact`, `beforeCreateInvoice` and `beforeCreatePayment` events, to change the data sent to Xero.

### Changed
- Xero contacts are now matched by email address without regard to letter case, and the address is no longer placed into a Xero filter expression.
- Update the minimum Auth requirement to `2.0.63`.

### Fixed
- Fixed organisations failing to connect with Xero apps created since March 2026, which no longer accept the broad `accounting.transactions` scope. The plugin now requests Xero’s `accounting.invoices` and `accounting.payments` scopes. Organisations that are already connected keep working, but need to be [reconnected](https://verbb.io/craft-plugins/xero/docs/v3/feature-tour/usage#reconnecting-older-organisations) before Xero retires the broad scope in September 2027.
- Fixed connecting an organisation signing you out of the control panel when `sameSiteCookieValue` is set to `Strict`. ([#14](https://github.com/verbb/xero/issues/14))
- Fixed shipping being sent to Xero more than once, or not at all, when Commerce splits an order’s shipping across several adjustments.
- Fixed tax included in order prices being added to Xero invoices again as an Additional Fees line.

## 3.1.0 - 2026-11-24

### Added
- Added a setup checklist to the Organisations page for new installs, which walks through the Xero app credentials, adding and connecting an organisation and mapping its accounts, and gives way to the organisations list once the first organisation is added.
- Added “No organisations yet” and “No Xero app credentials” empty states to the Organisations page, in place of the empty table and the old “Setup Required” message.

## 3.0.15 - 2026-11-01

### Fixed
- Fixed orders only being sent to the first Xero organisation, and being reported as failed, when “Create Payments” is disabled.
- Fixed PHP errors while creating a Xero contact, invoice or payment throwing a type error instead of being logged.
- Fixed the Delete button on the organisation edit page.

## 3.0.14 - 2026-10-22

### Changed
- Updated the frontend build toolchain to Vite 8.3.4.

## 3.0.13 - 2026-10-07

### Changed
- Require Verbb Base 3.0.20 or later so shared control-panel layouts use the current asset bundle namespace. ([verbb-base#3](https://github.com/verbb/verbb-base/issues/3))

## 3.0.12 - 2026-10-05

### Fixed
- Fixed a medium-severity incomplete cleanup vulnerability.
- Fixed a medium-severity improper exception handling vulnerability.

## 3.0.11 - 2026-10-02

### Changed
- Updated the required version of `verbb/base` to 3.0.19.

### Fixed
- Fixed medium-severity authorization bypass vulnerabilities.

## 3.0.10 - 2026-09-30

### Changed
- Route plugin settings through the plugin’s authorized settings controller.

### Fixed
- Fixed OAuth callback transaction validation.
- Fixed authorization for connecting and disconnecting OAuth organisations. ([GHSA-vfr3-g3p6-w84f](https://github.com/verbb/xero/security/advisories/GHSA-vfr3-g3p6-w84f))
- Fixed OAuth callback redirects being evaluated as Twig templates.

## 3.0.9 - 2026-09-20

### Fixed
- Prevent duplicate “Send to Xero” actions in the Craft Commerce order menu.

## 3.0.8 - 2026-09-14

### Changed
- Updated documentation for clearer, more consistent guidance.
- Clarified optional PHP configuration with focused examples and linkable setting details.

## 3.0.7 - 2026-09-13

### Changed
- Normalize plugin settings.

## 3.0.6 - 2026-07-15

### Added
- Add “Excluded Gateways” setting to prevent orders from selected payment gateways being synced to Xero.
- Add `beforeSendOrder` and `afterSendOrder` events.

## 3.0.5 - 2026-05-03

### Changed
- Bump `verbb/auth` to allow `firebase/php-jwt` 7.x.

## 3.0.4 - 2026-02-07

### Added
- Add `commerce-xero/orders/send` console command.
- Add debug logs for sending orders to Xero.
- Add “Send to Xero” button when editing an order in the control panel.

### Changed
- Update line item tax default value to be “Inclusive”.

### Fixed
- Fix line item discounts and tax not being calculated correctly.
- Fix a redirect error when connecting to a organisation in the control panel.
- Fix an error when creating a new organisation.
- Fix handling of tax items for orders.
- Fix “Line Item Tax” and “Invoices Status” not saving correctly for organisation settings.
- Fix non-GST tax not going through to Xero.
- Fix `Order::getUser()` Commerce deprecation.

## 3.0.3 - 2026-01-13

### Fixed
- Fix an error when connecting to an organisation where some accounts have no “Code” assigned.

## 3.0.2 - 2025-07-18

### Changed
- Bump `verbb/auth`.

## 3.0.1 - 2024-12-31

### Fixed
- Fix organisation validation occurring before being connected.
- Fix lack of error handling for organisations that have lost their connection.
- Fix lack of organisation name when saved, but not connected to a tenant.
- Improve instruction text for new organisations.

## 3.0.0 - 2024-10-22

### Changed
- Now requires Craft 5.0+.
- Now requires Craft Commerce 5.0+.

## 2.0.3 - 2026-05-03

### Changed
- Bump `verbb/auth` to allow `firebase/php-jwt` 7.x.

## 2.0.2 - 2025-07-18

### Changed
- Bump `verbb/auth`.

## 2.0.1 - 2024-12-31

### Fixed
- Fix organisation validation occurring before being connected.
- Fix lack of error handling for organisations that have lost their connection.
- Fix lack of organisation name when saved, but not connected to a tenant.
- Improve instruction text for new organisations.

## 2.0.0 - 2024-10-22

> {note} The plugin’s package name has changed to `verbb/xero`. Xero will need be updated to 2.0 from a terminal, by running `composer require verbb/xero && composer remove thejoshsmith/commerce-xero`.

### Added
- Added Organisations view.
- Added the ability to create multiple organisations, each pushing data to.
- Add the ability to set invoice status and line item type.

### Changed
- Migration to `verbb/xero`.
- Migration to `verbb/auth` for OAuth handling.
- Now requires Craft 4.0+.
- Now requires Craft Commerce 4.0+.

## 1.0.4.1 - 2021-03-09

### Fixed
- Fixed an issue with a migration that wasn't using Yii's table prefix syntax.

## 1.0.4 - 2021-03-09

### Fixed
- Fixed an issue with a DB where clause that wasn't using Yii's table prefix syntax.

## 1.0.3 - 2021-02-28

### Fixed
- Fixed an issue with PostgreSQL where boolean values were cast as integers and therefore failed model validation
- Re-enabled db transaction when saving connections

## 1.0.2 - 2021-02-28

### Changed
- Custom CP triggers are now supported
- Added a plugin description and settings shortcut

### Fixed
- Fixed an issue where Yii's dependency injection was creating an object without the required token parameter
- Fixed a minor issue where side bar meta instructions were showing pre Craft version 3.5.17
- Fixed an issue where the callback shown was hard coded to my dev callback URL 🤦
- Fixed an issue where certain DB columns weren't nullable

## 1.0.1 - 2021-02-15

### Fixed
- Fixed an issue where cp nav item wasn't showing sub menu
- Fixed a minor issue where a successful connection saved notice was always shown, even if it wasn't the case
- Improved robustness of selecting the current organisation with a db transaction

## 1.0.0 - 2021-02-13

### Changed
- Plugin has been shifted to a new repository `thejoshsmith/commerce-xero`
- Improved model validation

### Fixed
- Restored the "Send to Xero" functionality from completed orders
- Fixed a bug where switching organisations would overwrite the Xero connection ID with the plugin's connection ID

## 1.0.0-beta.2 - 2021-02-13

### Changed
- Users can now select from a list of organisations
- Improved multi-tenant support
- Users can now disconnect organisations programatically

### Fixed
- Fixed a bug where the current connection wasn't returning the right organisation

## 1.0.0-beta.1 - 2021-02-12

### Changed
- Added support for Xero OAuth 2.0
- Plugin now has a CP nav item
- Account code mappings and settings can be changed in production mode
- Refactored code base

## 0.9.3 - 2019-10-05

### Changed
- order items sent to Xero now use Crafts prodsuct description, which if isn't set defaults to title.
- fixed an issue where active carts weren't viewable when plugin was enabled.
- example xero.php config file include for multi environment setups.

## 0.9.2 - 2019-08-21

### Changed
- ca-bundle.crt is now required in settings, documentation has been updated. A ca-bundle file can easily be downloaded from github or firefox and then put in the same folder as your other cert files.

## 0.9.1 - 2019-08-01

### Fixed
- Fixed an issue where items where passing through an incorrect total

## 0.9.0 - 2019-07-20

### Added
- Initial BETA release
- Added ability to connect to Xero
- Added ability to configure Chart of Accounts
- Added ability autmatically send invoices to Xero
- Added ability to manually send invoices to Xero
