<?php
namespace verbb\xero\services;

use verbb\xero\Xero;
use verbb\xero\events\ContactEvent;
use verbb\xero\events\InvoiceEvent;
use verbb\xero\events\OrderEvent;
use verbb\xero\events\PaymentEvent;
use verbb\xero\models\Account;
use verbb\xero\models\Organisation;

use Craft;
use craft\base\Component;
use craft\elements\Address;
use craft\helpers\Json;

use craft\commerce\elements\Order;
use craft\commerce\models\LineItem;
use craft\commerce\models\OrderAdjustment;
use craft\commerce\records\TaxRate as TaxRateRecord;

use GuzzleHttp\Exception\RequestException;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use Psr\Http\Message\ResponseInterface;

use DateTime;
use Throwable;

class Service extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_BEFORE_SEND_ORDER = 'beforeSendOrder';
    public const EVENT_AFTER_SEND_ORDER = 'afterSendOrder';
    public const EVENT_BEFORE_CREATE_CONTACT = 'beforeCreateContact';
    public const EVENT_BEFORE_CREATE_INVOICE = 'beforeCreateInvoice';
    public const EVENT_BEFORE_CREATE_PAYMENT = 'beforeCreatePayment';


    // Public Methods
    // =========================================================================

    public function isOrderExcluded(Order $order): bool
    {
        $excludedGateways = Xero::$plugin->getSettings()->excludedGateways;

        if (!$excludedGateways) {
            return false;
        }

        $gateway = $order->getGateway();

        return $gateway && in_array($gateway->handle, $excludedGateways, true);
    }

    public function isOrderEligible(Order $order): bool
    {
        return (bool)$order->id &&
            $order->enabled &&
            $order->isCompleted &&
            $order->isPaid &&
            !$this->isOrderExcluded($order);
    }

    public function getEligibleOrderById(int $orderId): ?Order
    {
        $order = Order::find()->id($orderId)->one();

        return $order && $this->isOrderEligible($order) ? $order : null;
    }

    /**
     * Sends an order to every enabled organisation. `$error` is only set when sending fails, not when the order is skipped.
     */
    public function sendOrder(Order $order, ?string &$error = null): bool
    {
        $error = null;
        $orderId = (int)$order->id;
        $order = $orderId ? $this->getEligibleOrderById($orderId) : null;

        if (!$order) {
            Xero::info('Skipping order #{id} — the order is not eligible to be sent to Xero.', [
                'id' => $orderId,
            ]);

            return false;
        }

        // Fire a 'beforeSendOrder' event
        $event = new OrderEvent([
            'order' => $order,
        ]);
        $this->trigger(self::EVENT_BEFORE_SEND_ORDER, $event);

        if (!$event->isValid) {
            Xero::info('Skipping order #{id} — cancelled by beforeSendOrder event.', [
                'id' => $order->id,
            ]);

            return false;
        }

        Xero::info('Begin sending order #{id} to Xero.', [
            'id' => $order->id,
        ]);

        $success = false;

        // Trigger for all enabled organisations
        foreach (Xero::$plugin->getOrganisations()->getAllEnabledOrganisations() as $organisation) {
            Xero::info('Sending order to Xero Organisation `{org}`.', [
                'org' => $organisation->getName(),
            ]);

            $contact = $this->findOrCreateContact($organisation, $order, $error);

            if (!$contact) {
                Xero::info('Unable to find or create contact for order.');
                $error = $this->_getSendError($organisation, $error ?? Craft::t('commerce-xero', 'Xero didn’t return a contact.'));

                return false;
            }

            $invoice = $this->createInvoice($organisation, $contact, $order, $error);

            if (!$invoice) {
                Xero::info('Unable to create invoice for order.');
                $error = $this->_getSendError($organisation, $error ?? Craft::t('commerce-xero', 'Xero didn’t return an invoice.'));

                return false;
            }

            // Only continue to payment if a payment has been made and payments are enabled
            if (!$order->isPaid || !$organisation->createPayments) {
                Xero::info('Skipping payment for order #{id}. Paid = `{isPaid}`. Create = `{create}`.', [
                    'id' => $order->id,
                    'isPaid' => $order->isPaid,
                    'create' => $organisation->createPayments,
                ]);

                $success = true;

                continue;
            }

            // Xero only takes payments on approved invoices with an amount due, which leaves out free orders and orders
            // that were already sent, such as to one organisation before another failed.
            if (in_array($invoice['Status'] ?? null, ['DRAFT', 'SUBMITTED', 'PAID'], true) || (isset($invoice['AmountDue']) && (float)$invoice['AmountDue'] <= 0)) {
                Xero::info('Skipping payment for order #{id}, as its Xero invoice isn’t waiting for one.', [
                    'id' => $order->id,
                ]);

                $success = true;

                continue;
            }

            // Before we can make the payment we need to get the Account
            $account = $organisation->getAccountByCode($organisation->accountReceivable);

            if (!$account) {
                Xero::info('Unable to find account for `accountReceivable` {account}.', [
                    'account' => $organisation->accountReceivable
                ]);
                $error = $this->_getSendError($organisation, Craft::t('commerce-xero', 'Unable to find the account {account} to record the payment to.', ['account' => $organisation->accountReceivable]));

                return false;
            }

            $payment = $this->createPayment($organisation, $invoice, $account, $order, $error);

            if (!$payment) {
                Xero::info('Unable to make payment to Xero for order.');
                $error = $this->_getSendError($organisation, $error ?? Craft::t('commerce-xero', 'Xero didn’t return a payment.'));

                return false;
            }

            Xero::info('Successfully sent order #{id} to Xero.', [
                'id' => $order->id,
            ]);

            $success = true;
        }

        // Fire an 'afterSendOrder' event
        if ($success && $this->hasEventHandlers(self::EVENT_AFTER_SEND_ORDER)) {
            $this->trigger(self::EVENT_AFTER_SEND_ORDER, new OrderEvent([
                'order' => $order,
            ]));
        }

        return $success;
    }

    public function findOrCreateContact(Organisation $organisation, Order $order, ?string &$error = null): array
    {
        try {
            $user = $order->getCustomer();

            $contactEmail = $user ? $user->email : $order->getEmail();
            $contactName = $user ? $user->getName() : $order->getEmail();
            $contactFirstName = $user->firstName ?? null;
            $contactLastName = $user->lastName ?? null;

            $contact = $this->getContactByEmail($organisation, $contactEmail);

            // Addresses are only set on new contacts, so changes made to a contact in Xero are kept.
            if (!$contact) {
                $newContact = [
                    'Name' => $contactName,
                    'FirstName' => $contactFirstName,
                    'LastName' => $contactLastName,
                    'EmailAddress' => $contactEmail,
                ];

                if ($addresses = $this->_getContactAddresses($order)) {
                    $newContact['Addresses'] = $addresses;
                }

                // Fire a 'beforeCreateContact' event
                $event = new ContactEvent([
                    'organisation' => $organisation,
                    'order' => $order,
                    'contact' => $newContact,
                ]);
                $this->trigger(self::EVENT_BEFORE_CREATE_CONTACT, $event);

                $contact = $this->postContact($organisation, $event->contact);
            }

            return $contact;
        } catch (Throwable $e) {
            $error = $this->_handleException($e);
        }

        return [];
    }

    public function createInvoice(Organisation $organisation, array $contact, Order $order, ?string &$error = null): array
    {
        try {
            $taxes = $this->_getInvoiceTaxes($organisation, $order);

            $invoice = [
                'Status' => $organisation->accountInvoiceStatus,
                'Type' => 'ACCREC',
                'Contact' => [
                    'ContactID' => $contact['ContactID'],
                ],
                'LineAmountTypes' => $this->_getLineAmountTypes($organisation, $order, $taxes),
                'CurrencyCode' => $order->getPaymentCurrency(),
                'InvoiceNumber' => $order->reference,
                'SentToContact' => true,
                'DueDate' => (new DateTime())->format('Y-m-d'),
                'LineItems' => [],
            ];

            foreach ($order->getLineItems() as $orderItem) {
                $lineTax = $taxes['lineItems'][spl_object_id($orderItem)];

                $lineItem = [
                    'AccountCode' => $organisation->accountSales,
                    'Description' => $orderItem->description,
                    'Quantity' => $orderItem->qty,
                ];

                // Without a mapped tax rate, tax-inclusive lines use Xero's `BAS Excluded` tax rate.
                // Otherwise, Xero uses the account's default tax rate.
                if ($lineTax['type']) {
                    $lineItem['TaxType'] = $lineTax['type'];
                } elseif ($organisation->accountLineItemTax === 'Inclusive') {
                    $lineItem['TaxType'] = 'NONE';
                }

                if ($orderItem->salePrice > 0) {
                    $lineItem['UnitAmount'] = $this->formatAmount($orderItem->salePrice);
                } else {
                    $lineItem['UnitAmount'] = $this->formatAmount($orderItem->price);
                }

                if ($lineTax['amount'] !== null) {
                    $lineItem['TaxAmount'] = $this->formatAmount($lineTax['amount']);
                }

                if ($discount = $orderItem->getDiscount()) {
                    $lineItem['DiscountAmount'] = $this->formatAmount($discount * -1);
                }

                if ($organisation->updateInventory) {
                    $lineItem['ItemCode'] = $orderItem->sku;
                }

                $invoice['LineItems'][] = $lineItem;
            }

            // Commerce can split shipping across several order and line item adjustments, so send its total once.
            if ($shippingCost = $order->getTotalShippingCost()) {
                $shippingLine = [
                    'AccountCode' => $organisation->accountShipping,
                    'Description' => $this->_getShippingDescription($order),
                    'Quantity' => 1,
                    'UnitAmount' => $this->formatAmount($shippingCost),
                    'TaxType' => $taxes['shipping']['type'] ?? 'NONE',
                ];

                if ($taxes['shipping']['amount'] !== null) {
                    $shippingLine['TaxAmount'] = $this->formatAmount($taxes['shipping']['amount']);
                }

                $invoice['LineItems'][] = $shippingLine;
            }

            foreach ($order->getOrderAdjustments() as $adjustment) {
                if ($adjustment->type == 'discount') {
                    $invoice['LineItems'][] = [
                        'AccountCode' => $organisation->accountDiscounts,
                        'Description' => $adjustment->name,
                        'Quantity' => 1,
                        'UnitAmount' => $this->formatAmount($adjustment->amount),
                        'TaxType' => 'NONE',
                    ];
                } elseif ($adjustment->type == 'tax' && !$adjustment->included && !isset($taxes['absorbed'][spl_object_id($adjustment)])) {
                    $invoice['LineItems'][] = [
                        'AccountCode' => $organisation->accountAdditionalFees,
                        'Description' => $adjustment->name,
                        'Quantity' => 1,
                        'UnitAmount' => $this->formatAmount($adjustment->amount),
                        'TaxType' => 'NONE',
                    ];
                }
            }

            // Fire a 'beforeCreateInvoice' event
            $event = new InvoiceEvent([
                'organisation' => $organisation,
                'order' => $order,
                'invoice' => $invoice,
            ]);
            $this->trigger(self::EVENT_BEFORE_CREATE_INVOICE, $event);

            try {
                return $this->postInvoice($organisation, $event->invoice);
            } catch (Throwable $e) {
                // Xero rejects an invoice it already has once it's paid, so use that one when an order is sent again.
                if ($existing = $this->_getSentInvoice($organisation, $event->invoice, $e)) {
                    return $existing;
                }

                throw $e;
            }
        } catch (Throwable $e) {
            $error = $this->_handleException($e);
        }

        return [];
    }

    public function createPayment(Organisation $organisation, array $invoice, Account $account, Order $order, ?string &$error = null): array
    {
        try {
            $payment = [
                'Invoice' => $invoice,
                'Account' => $account,
                'Reference' => $order->getLastTransaction()->reference,
                'Amount' => $this->formatAmount($order->getTotalPaid()),
                'Date' => $order->datePaid->format('Y-m-d'),
            ];

            // Fire a 'beforeCreatePayment' event
            $event = new PaymentEvent([
                'organisation' => $organisation,
                'order' => $order,
                'payment' => $payment,
            ]);
            $this->trigger(self::EVENT_BEFORE_CREATE_PAYMENT, $event);

            return $this->postPayment($organisation, $event->payment);
        } catch (Throwable $e) {
            $error = $this->_handleException($e);
        }

        return [];
    }

    /**
     * Finds a Xero contact by email address.
     *
     * These request methods are shared by orders and subscription payments. They throw on API errors, so each caller
     * decides whether to log the error, record it or retry.
     */
    public function getContactByEmail(Organisation $organisation, ?string $email): array
    {
        // Search by email so the address never becomes part of a Xero `where` expression, then keep only an exact match.
        $response = $organisation->tenantRequest('GET', 'api.xro/2.0/Contacts', [
            'query' => [
                'searchTerm' => $email,
            ],
        ]);

        return $this->_findContactByEmail($response['Contacts'] ?? [], (string)$email);
    }

    public function postContact(Organisation $organisation, array $contact, ?string $idempotencyKey = null): array
    {
        $response = $organisation->tenantRequest('POST', 'api.xro/2.0/Contacts', $this->_getRequestOptions($contact, $idempotencyKey));

        return $response['Contacts'][0] ?? [];
    }

    public function postInvoice(Organisation $organisation, array $invoice, ?string $idempotencyKey = null): array
    {
        $response = $organisation->tenantRequest('POST', 'api.xro/2.0/Invoices', $this->_getRequestOptions([
            'Invoices' => [$invoice],
        ], $idempotencyKey));

        return $response['Invoices'][0] ?? [];
    }

    public function postPayment(Organisation $organisation, array $payment, ?string $idempotencyKey = null): array
    {
        $response = $organisation->tenantRequest('POST', 'api.xro/2.0/Payments', $this->_getRequestOptions([
            'Payments' => [$payment],
        ], $idempotencyKey));

        return $response['Payments'][0] ?? [];
    }

    public function getSalesInvoiceByNumber(Organisation $organisation, string $invoiceNumber): array
    {
        $response = $organisation->tenantRequest('GET', 'api.xro/2.0/Invoices', [
            'query' => [
                'InvoiceNumbers' => $invoiceNumber,
                'Statuses' => 'DRAFT,SUBMITTED,AUTHORISED,PAID',
            ],
        ]);

        // Xero matches invoice numbers loosely, so keep only an exact sales invoice match.
        foreach ($response['Invoices'] ?? [] as $invoice) {
            if (($invoice['Type'] ?? 'ACCREC') === 'ACCREC' && ($invoice['InvoiceNumber'] ?? null) === $invoiceNumber) {
                return $invoice;
            }
        }

        return [];
    }

    public function formatAmount(float $number, int $precision = 2): string
    {
        return number_format($number, $precision, '.', '');
    }

    public function formatContactAddress(string $addressType, Address $address): array
    {
        $contactAddress = [
            'AddressType' => $addressType,
            'City' => $address->getLocality(),
            'Region' => $address->getAdministrativeArea(),
            'PostalCode' => $address->getPostalCode(),
            'AttentionTo' => $address->fullName,
        ];

        if ($countryCode = $address->getCountryCode()) {
            $contactAddress['Country'] = Craft::$app->getAddresses()->getCountryRepository()->get($countryCode)->getName();
        }

        // Xero has four address lines, so a company name goes first when there is one.
        $lines = array_values(array_filter([
            $address->getOrganization(),
            $address->getAddressLine1(),
            $address->getAddressLine2(),
            $address->getAddressLine3(),
        ]));

        foreach (array_slice($lines, 0, 4) as $index => $line) {
            $contactAddress['AddressLine' . ($index + 1)] = $line;
        }

        return array_filter($contactAddress, fn($value) => $value !== null && $value !== '');
    }

    /**
     * Returns the most useful text for a failed Xero request, which for Guzzle errors is Xero's response body.
     */
    public function getApiErrorMessage(Throwable $e): string
    {
        // Check for Guzzle errors, which are truncated in the exception `getMessage()`.
        if ($e instanceof RequestException && $e->getResponse()) {
            return (string)$e->getResponse()->getBody();
        }

        return $e->getMessage();
    }

    /**
     * Reads the status, body, retry delay and a readable message from a failed Xero request.
     */
    public function getApiErrorDetails(Throwable $e): array
    {
        $response = null;
        $body = '';

        if ($e instanceof RequestException) {
            $response = $e->getResponse();
        } elseif ($e instanceof IdentityProviderException) {
            $responseBody = $e->getResponseBody();

            if ($responseBody instanceof ResponseInterface) {
                $response = $responseBody;
            } else {
                $body = is_string($responseBody) ? $responseBody : (string)Json::encode($responseBody);
            }
        }

        if ($response) {
            $body = (string)$response->getBody();
        }

        $retryAfter = $response && $response->hasHeader('Retry-After') ? (int)$response->getHeaderLine('Retry-After') : null;

        return [
            'status' => $response ? $response->getStatusCode() : (int)$e->getCode(),
            'body' => $body,
            'retryAfter' => $retryAfter ?: null,
            'message' => $this->_getXeroErrorMessage($body) ?? $e->getMessage(),
        ];
    }


    // Private Methods
    // =========================================================================

    private function _getSendError(Organisation $organisation, string $message): string
    {
        return $organisation->getName() . ': ' . $message;
    }

    /**
     * Finds the invoice an earlier attempt created, when that's why Xero rejected this one.
     */
    private function _getSentInvoice(Organisation $organisation, array $invoice, Throwable $e): array
    {
        $invoiceNumber = $invoice['InvoiceNumber'] ?? null;
        $error = $this->getApiErrorDetails($e);

        if (!$invoiceNumber || $error['status'] !== 400) {
            return [];
        }

        $existing = $this->getSalesInvoiceByNumber($organisation, $invoiceNumber);

        // Another site sending to this organisation could use the same number for a different customer.
        if (
            !$existing ||
            ($existing['Contact']['ContactID'] ?? null) !== ($invoice['Contact']['ContactID'] ?? null) ||
            ($existing['CurrencyCode'] ?? null) !== ($invoice['CurrencyCode'] ?? null)
        ) {
            return [];
        }

        // An unpaid invoice can be rejected for other reasons, such as an archived account, which need to be reported.
        $isDuplicate = stripos($error['body'], 'must be unique') !== false;

        return $isDuplicate || ($existing['Status'] ?? null) === 'PAID' ? $existing : [];
    }

    private function _getRequestOptions(array $json, ?string $idempotencyKey): array
    {
        $options = ['json' => $json];

        // Xero replays the first response for a repeated key, so a retry after a lost response doesn't create a duplicate.
        if ($idempotencyKey) {
            $options['headers']['Idempotency-Key'] = substr($idempotencyKey, 0, 128);
        }

        return $options;
    }

    /**
     * Returns whether Xero should read the invoice's line amounts as including tax, which applies to the whole invoice.
     */
    private function _getLineAmountTypes(Organisation $organisation, Order $order, array $taxes): string
    {
        if ($organisation->accountLineItemTax !== 'Inclusive') {
            return 'Exclusive';
        }

        // Xero leaves tax that Commerce added on top of a line's price out of an inclusive invoice's total, so the
        // invoice would be less than the order.
        foreach ($order->getLineItems() as $lineItem) {
            if ($lineItem->getTax()) {
                return 'Exclusive';
            }
        }

        // Without included tax to record, the lines already add up to the order as exclusive, which is Xero's default.
        $includedTax = array_filter([...array_column($taxes['lineItems'], 'amount'), $taxes['shipping']['amount']]);

        return $includedTax ? 'Inclusive' : 'Exclusive';
    }

    private function _getInvoiceTaxes(Organisation $organisation, Order $order): array
    {
        $taxes = [
            'lineItems' => [],
            'shipping' => ['type' => null, 'amount' => null],
            'absorbed' => [],
        ];

        $lineItems = $order->getLineItems();

        if (!$organisation->hasTaxTypeMapping()) {
            foreach ($lineItems as $lineItem) {
                $taxes['lineItems'][spl_object_id($lineItem)] = ['type' => null, 'amount' => $lineItem->getTax() ?: null];
            }

            return $taxes;
        }

        // Count the tax Xero records for this line amount type: tax added on top, or tax already in the price.
        $inclusive = $organisation->accountLineItemTax === 'Inclusive';
        $isCounted = fn(OrderAdjustment $adjustment): bool => $adjustment->included === $inclusive;

        $orderTaxes = array_filter($order->getOrderAdjustments(), fn(OrderAdjustment $adjustment) => $adjustment->type === 'tax');
        $orderPriceTaxes = array_filter($orderTaxes, fn(OrderAdjustment $adjustment) => $this->_getTaxable($adjustment) === TaxRateRecord::TAXABLE_ORDER_TOTAL_PRICE);
        $orderShippingTaxes = array_filter($orderTaxes, fn(OrderAdjustment $adjustment) => $this->_getTaxable($adjustment) === TaxRateRecord::TAXABLE_ORDER_TOTAL_SHIPPING);

        // Shipping is one invoice line, so it takes the tax that Commerce charged on shipping across the whole order.
        $shippingSources = array_values($orderShippingTaxes);
        $shippingShares = [];

        foreach ($lineItems as $lineItem) {
            $key = spl_object_id($lineItem);
            $shippingShares[$key] = 0.0;

            foreach ($this->_getLineItemTaxes($lineItem) as $adjustment) {
                if (!in_array($this->_getTaxable($adjustment), [TaxRateRecord::TAXABLE_SHIPPING, TaxRateRecord::TAXABLE_PRICE_SHIPPING], true)) {
                    continue;
                }

                $shippingSources[] = $adjustment;

                if ($isCounted($adjustment)) {
                    $shippingShares[$key] += $this->_getShippingTaxShare($lineItem, $adjustment);
                }
            }
        }

        $shippingType = $shippingSources ? $this->_resolveTaxType($organisation, $shippingSources) : $organisation->untaxedTaxType;

        if ($shippingType) {
            $amount = array_sum($shippingShares);

            foreach ($orderShippingTaxes as $adjustment) {
                if ($isCounted($adjustment)) {
                    $amount += $adjustment->amount;
                    $taxes['absorbed'][spl_object_id($adjustment)] = true;
                }
            }

            $taxes['shipping'] = ['type' => $shippingType, 'amount' => round($amount, 2)];
        }

        // Spread order-level tax across the taxable line items it was charged on, so no separate tax line is needed.
        $allocated = [];

        if ($orderPriceTaxes && $this->_resolveTaxType($organisation, $orderPriceTaxes)) {
            $weights = [];

            foreach ($lineItems as $lineItem) {
                if ($lineItem->getIsTaxable()) {
                    $weights[spl_object_id($lineItem)] = $lineItem->getTaxableSubtotal(TaxRateRecord::TAXABLE_PRICE);
                }
            }

            if (array_sum($weights) != 0) {
                $amount = 0.0;

                foreach ($orderPriceTaxes as $adjustment) {
                    if ($isCounted($adjustment)) {
                        $amount += $adjustment->amount;
                        $taxes['absorbed'][spl_object_id($adjustment)] = true;
                    }
                }

                $allocated = $this->_allocate($amount, $weights);
            }
        }

        foreach ($lineItems as $lineItem) {
            $key = spl_object_id($lineItem);
            $lineTaxes = $this->_getLineItemTaxes($lineItem);

            $sources = array_filter($lineTaxes, fn(OrderAdjustment $adjustment) => $this->_getTaxable($adjustment) !== TaxRateRecord::TAXABLE_SHIPPING);

            if ($lineItem->getIsTaxable()) {
                $sources = array_merge($sources, array_values($orderPriceTaxes));
            }

            $type = $sources ? $this->_resolveTaxType($organisation, $sources) : $organisation->untaxedTaxType;

            // An unmapped tax-inclusive line keeps sending its tax the same way as before mapping existed.
            if (!$type && $inclusive) {
                $taxes['lineItems'][$key] = ['type' => null, 'amount' => $lineItem->getTax() ?: null];

                continue;
            }

            $amount = 0.0;

            foreach ($lineTaxes as $adjustment) {
                if ($isCounted($adjustment)) {
                    $amount += $adjustment->amount;
                }
            }

            if ($shippingType) {
                $amount -= $shippingShares[$key];
            }

            $amount = round($amount + ($allocated[$key] ?? 0), 2);

            // A mapped line always sends its tax, even when it's zero, so Xero doesn't calculate its own.
            $taxes['lineItems'][$key] = ['type' => $type, 'amount' => $type || $amount ? $amount : null];
        }

        return $taxes;
    }

    private function _getLineItemTaxes(LineItem $lineItem): array
    {
        return array_values(array_filter($lineItem->getAdjustments(), fn(OrderAdjustment $adjustment) => $adjustment->type === 'tax'));
    }

    private function _getTaxable(OrderAdjustment $adjustment): ?string
    {
        return $adjustment->sourceSnapshot['taxable'] ?? null;
    }

    private function _getShippingTaxShare(LineItem $lineItem, OrderAdjustment $adjustment): float
    {
        if ($this->_getTaxable($adjustment) === TaxRateRecord::TAXABLE_SHIPPING) {
            return $adjustment->amount;
        }

        // Tax on price and shipping together is split by how much of the taxable amount is shipping.
        $taxableAmount = $lineItem->getTaxableSubtotal(TaxRateRecord::TAXABLE_PRICE_SHIPPING);

        if (!$taxableAmount) {
            return 0.0;
        }

        return round($adjustment->amount * $lineItem->getShippingCost() / $taxableAmount, 2);
    }

    private function _resolveTaxType(Organisation $organisation, array $adjustments): ?string
    {
        $taxTypes = [];

        foreach ($adjustments as $adjustment) {
            $taxType = $organisation->getMappedTaxType($adjustment->sourceSnapshot['id'] ?? null);

            if (!$taxType) {
                return null;
            }

            $taxTypes[$taxType] = true;
        }

        // Xero allows one tax rate per line, so differing rates fall back to the default.
        if (count($taxTypes) > 1) {
            Xero::info('Commerce tax rates mapped to different Xero tax rates apply to the same invoice line, so it uses the default tax rate.');

            return null;
        }

        return array_key_first($taxTypes);
    }

    private function _allocate(float $amount, array $weights): array
    {
        $total = array_sum($weights);
        $lastKey = array_key_last($weights);
        $allocated = 0.0;
        $shares = [];

        // The last share takes any rounding remainder so the shares add up exactly.
        foreach ($weights as $key => $weight) {
            $shares[$key] = $key === $lastKey ? round($amount - $allocated, 2) : round($amount * $weight / $total, 2);
            $allocated += $shares[$key];
        }

        return $shares;
    }

    private function _findContactByEmail(array $contacts, string $email): array
    {
        if ($email === '') {
            return [];
        }

        // Xero's search also matches names and partial addresses, and email addresses aren't case-sensitive in practice.
        foreach ($contacts as $contact) {
            if (strcasecmp((string)($contact['EmailAddress'] ?? ''), $email) === 0) {
                return $contact;
            }
        }

        return [];
    }

    private function _getContactAddresses(Order $order): array
    {
        $addresses = [];

        // Xero shows its postal address on invoices, and its street address as where goods are delivered.
        foreach (['POBOX' => $order->getBillingAddress(), 'STREET' => $order->getShippingAddress()] as $addressType => $address) {
            if ($address) {
                $addresses[] = $this->formatContactAddress($addressType, $address);
            }
        }

        return $addresses;
    }

    private function _getShippingDescription(Order $order): string
    {
        $adjustments = array_merge($order->getOrderAdjustments(), $order->getAdjustments());

        foreach ($adjustments as $adjustment) {
            if ($adjustment->type === 'shipping' && $adjustment->name) {
                return $adjustment->name;
            }
        }

        return $order->shippingMethodName ?: Craft::t('commerce-xero', 'Shipping');
    }

    private function _getXeroErrorMessage(string $body): ?string
    {
        $data = Json::decodeIfJson($body);

        if (!is_array($data)) {
            return $body !== '' ? mb_substr($body, 0, 500) : null;
        }

        // Xero lists validation errors on each element it rejected, which say more than the top-level message.
        $messages = [];

        foreach ($data['Elements'] ?? [] as $element) {
            foreach ($element['ValidationErrors'] ?? [] as $validationError) {
                if (!empty($validationError['Message'])) {
                    $messages[] = $validationError['Message'];
                }
            }
        }

        if ($messages) {
            return implode(' ', array_unique($messages));
        }

        return $data['Message'] ?? $data['Detail'] ?? $data['Title'] ?? null;
    }

    private function _handleException(Throwable $e): string
    {
        Xero::error(Craft::t('commerce-xero', 'API error: “{message}” {file}:{line}', [
            'message' => $this->getApiErrorMessage($e),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]));

        return $this->getApiErrorDetails($e)['message'];
    }
}
