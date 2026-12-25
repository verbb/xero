# Configuration

You can customise Xero’s settings using a PHP configuration file. This is optional: each setting has a default, so you only need to include the values you want to change.

To override a setting, create `commerce-xero.php` in your Craft project’s `/config` directory and return an array of setting names and values. For example, the following will change the name displayed in the control panel:

```php
<?php

return [
    'pluginName' => 'Xero Tools',
];
```

All other settings keep their defaults. Add any further settings you want to change to the same array. The options below explain the available settings and their defaults. You can also manage many of these settings in the control panel under **Xero → Settings**.

## Configuration Options

::: reference
### `pluginName`

**Type:** `string` · **Default:** `'Xero'`

The name displayed for the plugin in the control panel.
:::

::: reference
### `clientId`

**Type:** `string|null` · **Default:** `null`

The Client ID of your Xero app, which is required to connect an organisation. It can be an environment variable, such as `'$XERO_CLIENT_ID'`.
:::

::: reference
### `clientSecret`

**Type:** `string|null` · **Default:** `null`

The Client Secret of your Xero app, which is required to connect an organisation. Use an environment variable, such as `'$XERO_CLIENT_SECRET'`, to keep it out of your project’s code.
:::

::: reference
### `excludedGateways`

**Type:** `array` · **Default:** `[]`

An array of Commerce payment gateway handles. Orders paid with these gateways, and [subscription payments](../feature-tour/subscriptions.md) from them, aren’t sent to Xero.
:::
