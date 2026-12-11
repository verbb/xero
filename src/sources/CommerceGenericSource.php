<?php
namespace verbb\xero\sources;

use verbb\xero\base\SubscriptionSourceInterface;
use verbb\xero\models\SubscriptionPayment;

use Craft;

use DateTime;

use craft\commerce\elements\Subscription;
use craft\commerce\models\subscriptions\SubscriptionPayment as CommerceSubscriptionPayment;

/**
 * Reads any gateway's subscription payment, using only what Commerce guarantees: the amount, currency, date and reference.
 *
 * The charge becomes a single invoice line for the plan, with no tax detail, so Xero works out tax from the
 * organisation's subscription tax settings.
 */
class CommerceGenericSource implements SubscriptionSourceInterface
{
    // Public Methods
    // =========================================================================

    public function supportsPayment(Subscription $subscription, CommerceSubscriptionPayment $payment): bool
    {
        return true;
    }

    public function getHandle(): string
    {
        return 'commerce';
    }

    public function createPayment(Subscription $subscription, CommerceSubscriptionPayment $payment, ?DateTime $paidUntil = null): SubscriptionPayment
    {
        $amount = round($payment->paymentAmount, 4);

        return new SubscriptionPayment([
            'subscriptionId' => $subscription->id,
            'gatewayId' => $subscription->gatewayId,
            'paymentKey' => $this->getPaymentKey($subscription, $payment),
            'source' => $this->getHandle(),
            'reference' => $payment->paymentReference ?: null,
            'amount' => $amount,
            'amountPaid' => $amount,
            'currency' => $payment->paymentCurrency->getCode(),
            'paymentDate' => $payment->paymentDate,
            'data' => [
                'lines' => [
                    $this->getPlanLine($subscription, $amount, $payment->paymentDate, $paidUntil),
                ],
                'taxReported' => false,
                'customer' => [],
            ],
        ]);
    }

    /**
     * A key that stays the same each time the gateway reports this payment, from the event or its payment history.
     */
    public function getPaymentKey(Subscription $subscription, CommerceSubscriptionPayment $payment): string
    {
        return 'payment-' . sha1(implode('|', [
            $subscription->gatewayId,
            $subscription->reference,
            $payment->paymentReference,
            $payment->paymentDate->getTimestamp(),
            number_format($payment->paymentAmount, 4, '.', ''),
        ]));
    }

    public function getPlanLine(Subscription $subscription, float $amount, ?DateTime $periodStart = null, ?DateTime $periodEnd = null): array
    {
        return [
            'description' => $this->getLineDescription(Craft::t('commerce-xero', '{plan} subscription', ['plan' => $subscription->getPlanName()]), $periodStart, $periodEnd),
            'quantity' => 1,
            'net' => $amount,
            'tax' => null,
            'discount' => 0,
            'discountExcludingTax' => 0,
        ];
    }

    public function getLineDescription(string $description, ?DateTime $periodStart = null, ?DateTime $periodEnd = null): string
    {
        $formatter = Craft::$app->getFormatter();

        if ($periodStart && $periodEnd) {
            return Craft::t('commerce-xero', '{description} ({start} to {end})', [
                'description' => $description,
                'start' => $formatter->asDate($periodStart, 'medium'),
                'end' => $formatter->asDate($periodEnd, 'medium'),
            ]);
        }

        return $description;
    }
}
