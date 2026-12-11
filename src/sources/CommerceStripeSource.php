<?php
namespace verbb\xero\sources;

use verbb\xero\Xero;
use verbb\xero\models\SubscriptionPayment;

use craft\helpers\DateTimeHelper;
use craft\helpers\Json;

use DateTime;
use Throwable;

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Subscription;
use craft\commerce\models\subscriptions\SubscriptionPayment as CommerceSubscriptionPayment;

/**
 * Reads payments from the Commerce Stripe gateway, which passes the whole Stripe invoice as the payment's response.
 *
 * The invoice gives its ID (a key that's the same for the first attempt, retries and payment history), number,
 * lines with periods and prorations, discounts, tax and customer details. It's detected from the response itself, not
 * the gateway class, so the Stripe gateway stays an optional dependency.
 */
class CommerceStripeSource extends CommerceGenericSource
{
    // Public Methods
    // =========================================================================

    public function supportsPayment(Subscription $subscription, CommerceSubscriptionPayment $payment): bool
    {
        return $this->getStripeInvoice($payment) !== null;
    }

    public function getHandle(): string
    {
        return 'stripe';
    }

    public function getStripeInvoice(CommerceSubscriptionPayment $payment): ?array
    {
        $invoice = isset($payment->response) ? Json::decodeIfJson($payment->response) : null;

        if (!is_array($invoice) || ($invoice['object'] ?? null) !== 'invoice' || !str_starts_with((string)($invoice['id'] ?? ''), 'in_')) {
            return null;
        }

        return $invoice;
    }

    public function createPayment(Subscription $subscription, CommerceSubscriptionPayment $payment, ?DateTime $paidUntil = null): SubscriptionPayment
    {
        $invoice = $this->getStripeInvoice($payment) ?? [];
        $currency = strtoupper((string)($invoice['currency'] ?? '')) ?: $payment->paymentCurrency->getCode();
        $divisor = 10 ** $this->_getSubunits($currency);

        // Stripe amounts are integers in the currency's smallest unit.
        $total = (int)($invoice['total'] ?? $invoice['amount_due'] ?? round($payment->paymentAmount * $divisor));
        $amountPaid = isset($invoice['amount_paid']) ? (int)$invoice['amount_paid'] / $divisor : $payment->paymentAmount;
        $paidAt = $invoice['status_transitions']['paid_at'] ?? null;
        $taxReported = isset($invoice['tax']);

        $lines = $this->_getLines($subscription, $invoice, $total, $divisor);

        if ($lines === null) {
            // Without a full set of lines that add up to the total, send the plan as one line so Xero still matches Stripe.
            $tax = $taxReported ? (int)$invoice['tax'] : 0;
            [$periodStart, $periodEnd] = $this->_getSubscriptionPeriod($invoice);
            $line = $this->getPlanLine($subscription, ($total - $tax) / $divisor, $periodStart, $periodEnd);
            $line['tax'] = $taxReported ? $tax / $divisor : null;
            $lines = [$line];
        }

        return new SubscriptionPayment([
            'subscriptionId' => $subscription->id,
            'gatewayId' => $subscription->gatewayId,
            'paymentKey' => (string)$invoice['id'],
            'source' => $this->getHandle(),
            'reference' => ($invoice['charge'] ?? null) ?: ($payment->paymentReference ?: null),
            'invoiceNumber' => ($invoice['number'] ?? null) ?: null,
            'amount' => round($total / $divisor, 4),
            'amountPaid' => round($amountPaid, 4),
            'currency' => $currency,
            'paymentDate' => $this->_toDateTime($paidAt) ?? $payment->paymentDate,
            'data' => [
                'lines' => $lines,
                'taxReported' => $taxReported,
                'customer' => [
                    'email' => $invoice['customer_email'] ?? null,
                    'name' => $invoice['customer_name'] ?? null,
                    'address' => $invoice['customer_address'] ?? null,
                    'shippingAddress' => $invoice['customer_shipping']['address'] ?? null,
                ],
                'stripeInvoiceId' => $invoice['id'],
                'billingReason' => $invoice['billing_reason'] ?? null,
            ],
        ]);
    }


    // Private Methods
    // =========================================================================

    /**
     * Builds gateway-neutral lines from the Stripe invoice lines, or returns null when they can't be trusted to add up.
     *
     * Each line keeps its amount after discounts without tax (`net`), the tax Stripe charged on it, and its discount
     * both with and without tax. The send step then picks the figures that suit each organisation's line amount type.
     */
    private function _getLines(Subscription $subscription, array $invoice, int $total, int $divisor): ?array
    {
        $stripeLines = $invoice['lines']['data'] ?? [];

        // Stripe only embeds the first page of lines, so a longer invoice falls back to a single line.
        if (!$stripeLines || ($invoice['lines']['has_more'] ?? false)) {
            return null;
        }

        $lines = [];
        $sum = 0;

        foreach ($stripeLines as $stripeLine) {
            $amount = (int)($stripeLine['amount'] ?? 0);
            $tax = array_sum(array_map(fn($taxAmount) => (int)($taxAmount['amount'] ?? 0), $stripeLine['tax_amounts'] ?? []));
            $discount = array_sum(array_map(fn($discountAmount) => (int)($discountAmount['amount'] ?? 0), $stripeLine['discount_amounts'] ?? []));
            $inclusive = ($stripeLine['price']['tax_behavior'] ?? null) === 'inclusive';

            foreach ($stripeLine['tax_amounts'] ?? [] as $taxAmount) {
                $inclusive = $inclusive || !empty($taxAmount['inclusive']);
            }

            // A line's amount is before discounts, and includes tax when its price is tax-inclusive. Stripe works
            // out tax after discounts.
            $net = $inclusive ? $amount - $discount - $tax : $amount - $discount;
            $discountExcludingTax = $inclusive && ($net + $tax) !== 0 ? (int)round($discount * $net / ($net + $tax)) : $discount;
            $quantity = (int)($stripeLine['quantity'] ?? 1) ?: 1;

            $lines[] = [
                'description' => $this->getLineDescription(
                    (string)(($stripeLine['description'] ?? null) ?: $subscription->getPlanName()),
                    $this->_toDateTime($stripeLine['period']['start'] ?? null),
                    $this->_toDateTime($stripeLine['period']['end'] ?? null),
                ),
                'quantity' => $quantity,
                'net' => $net / $divisor,
                'tax' => isset($invoice['tax']) ? $tax / $divisor : null,
                'discount' => $discount / $divisor,
                'discountExcludingTax' => $discountExcludingTax / $divisor,
                'proration' => (bool)($stripeLine['proration'] ?? false),
            ];

            $sum += $net + $tax;
        }

        if ($sum !== $total) {
            Xero::info('Stripe invoice {id} lines add up to {sum}, not its total of {total}, so it’s sent to Xero as one line.', [
                'id' => $invoice['id'] ?? '',
                'sum' => $sum,
                'total' => $total,
            ]);

            return null;
        }

        return $lines;
    }

    /**
     * The billing period from the invoice's subscription line. The invoice's own period looks back to the previous
     * one, so it doesn't describe what was charged for.
     */
    private function _getSubscriptionPeriod(array $invoice): array
    {
        foreach ($invoice['lines']['data'] ?? [] as $stripeLine) {
            if (($stripeLine['type'] ?? null) === 'subscription' && empty($stripeLine['proration'])) {
                return [$this->_toDateTime($stripeLine['period']['start'] ?? null), $this->_toDateTime($stripeLine['period']['end'] ?? null)];
            }
        }

        return [null, null];
    }

    private function _getSubunits(string $currency): int
    {
        try {
            return (int)Commerce::getInstance()->getCurrencies()->getSubunitFor($currency);
        } catch (Throwable) {
            return 2;
        }
    }

    private function _toDateTime(mixed $timestamp): ?DateTime
    {
        if (!$timestamp) {
            return null;
        }

        return DateTimeHelper::toDateTime($timestamp) ?: null;
    }
}
