<?php
namespace verbb\xero\models;

use verbb\xero\Xero;

use Craft;
use craft\base\Model;

use DateTime;

/**
 * Tracks one subscription charge for one organisation, keeping each Xero ID as soon as Xero returns it.
 */
class SubscriptionPaymentOrganisation extends Model
{
    // Constants
    // =========================================================================

    public const STATUS_PENDING = 'pending';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';


    // Properties
    // =========================================================================

    public ?int $id = null;
    public ?int $subscriptionPaymentId = null;
    public ?int $organisationId = null;
    public string $status = self::STATUS_PENDING;
    public ?string $xeroContactId = null;
    public ?string $xeroInvoiceId = null;
    public ?string $xeroInvoiceNumber = null;
    public ?string $xeroPaymentId = null;
    public ?string $xeroCreditNoteId = null;
    public ?string $error = null;
    public int $attempts = 0;
    public ?DateTime $dateSent = null;
    public ?DateTime $dateCreated = null;
    public ?DateTime $dateUpdated = null;
    public ?string $uid = null;


    // Public Methods
    // =========================================================================

    public function getOrganisation(): ?Organisation
    {
        return $this->organisationId ? Xero::$plugin->getOrganisations()->getOrganisationById($this->organisationId) : null;
    }

    public function getIsSent(): bool
    {
        return $this->status === self::STATUS_SENT;
    }

    public function getStatusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_SENT => Craft::t('commerce-xero', 'Sent'),
            self::STATUS_FAILED => Craft::t('commerce-xero', 'Failed'),
            self::STATUS_SKIPPED => Craft::t('commerce-xero', 'Skipped'),
            default => Craft::t('commerce-xero', 'Pending'),
        };
    }

    public function getStatusColor(): string
    {
        return match ($this->status) {
            self::STATUS_SENT => 'green',
            self::STATUS_FAILED => 'red',
            self::STATUS_SKIPPED => 'grey',
            default => 'orange',
        };
    }

    public function getXeroInvoiceUrl(): ?string
    {
        if (!$this->xeroInvoiceId) {
            return null;
        }

        return 'https://go.xero.com/AccountsReceivable/View.aspx?InvoiceID=' . rawurlencode($this->xeroInvoiceId);
    }
}
