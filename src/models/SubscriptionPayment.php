<?php
namespace verbb\xero\models;

use verbb\xero\Xero;

use craft\base\Model;
use craft\helpers\Json;

use DateTime;

use craft\commerce\elements\Subscription;

/**
 * A subscription charge tracked for sending to Xero.
 *
 * Sources fill it from a Commerce subscription payment. Its `data` keeps a gateway-neutral snapshot of the charge
 * (invoice lines, tax, discounts, customer details and period), so retries never depend on the gateway's history.
 */
class SubscriptionPayment extends Model
{
    // Properties
    // =========================================================================

    public ?int $id = null;
    public ?int $subscriptionId = null;
    public ?int $gatewayId = null;
    public ?string $paymentKey = null;
    public ?string $source = null;
    public ?string $reference = null;
    public ?string $invoiceNumber = null;
    public float $amount = 0;
    public float $amountPaid = 0;
    public ?string $currency = null;
    public ?DateTime $paymentDate = null;
    public ?float $refundedAmount = null;
    public ?DateTime $dateCreated = null;
    public ?DateTime $dateUpdated = null;
    public ?string $uid = null;

    private array $_data = [];
    private ?Subscription $_subscription = null;
    private ?array $_organisationRows = null;


    // Public Methods
    // =========================================================================

    public function getData(): array
    {
        return $this->_data;
    }

    public function setData(array|string|null $value): void
    {
        if (is_string($value)) {
            $value = Json::decodeIfJson($value);
        }

        $this->_data = is_array($value) ? $value : [];
    }

    public function getSubscription(): ?Subscription
    {
        if (!$this->_subscription && $this->subscriptionId) {
            $this->_subscription = Subscription::find()->id($this->subscriptionId)->status(null)->one();
        }

        return $this->_subscription;
    }

    public function setSubscription(?Subscription $subscription): void
    {
        $this->_subscription = $subscription;
        $this->subscriptionId = $subscription?->id;
    }

    public function getOrganisationRows(): array
    {
        if ($this->_organisationRows === null) {
            $this->_organisationRows = $this->id ? Xero::$plugin->getSubscriptionPayments()->getOrganisationRowsByPaymentId($this->id) : [];
        }

        return $this->_organisationRows;
    }

    public function resetOrganisationRows(): void
    {
        $this->_organisationRows = null;
    }

    public function getIsRefunded(): bool
    {
        return $this->refundedAmount !== null && $this->refundedAmount > 0;
    }

    /**
     * Whether Xero's invoice total won't match the amount paid, such as when a customer's credit balance paid part of it.
     */
    public function getIsPartlyPaid(): bool
    {
        return round($this->amountPaid, 2) < round($this->amount, 2);
    }

    public function getPlanId(): ?int
    {
        return $this->getSubscription()?->planId;
    }
}
