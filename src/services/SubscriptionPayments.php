<?php
namespace verbb\xero\services;

use verbb\xero\Xero;
use verbb\xero\base\SubscriptionSourceInterface;
use verbb\xero\events\SendSubscriptionPaymentEvent;
use verbb\xero\events\SubscriptionContactEvent;
use verbb\xero\events\SubscriptionInvoiceEvent;
use verbb\xero\events\SubscriptionPaymentEvent;
use verbb\xero\models\Organisation;
use verbb\xero\models\SubscriptionPayment;
use verbb\xero\models\SubscriptionPaymentOrganisation;
use verbb\xero\queue\jobs\ReconcileSubscriptionPayments;
use verbb\xero\queue\jobs\SendSubscriptionPaymentToXero;
use verbb\xero\sources\CommerceGenericSource;
use verbb\xero\sources\CommerceStripeSource;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;

use yii\base\Event;
use yii\db\IntegrityException;

use DateTime;
use DateTimeZone;
use Exception;
use Throwable;

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Subscription;
use craft\commerce\events\SubscriptionEvent;
use craft\commerce\events\SubscriptionPaymentEvent as CommerceSubscriptionPaymentEvent;
use craft\commerce\models\subscriptions\SubscriptionPayment as CommerceSubscriptionPayment;

use GuzzleHttp\Exception\RequestException;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use Psr\Http\Message\ResponseInterface;

/**
 * Sends Commerce subscription payments to Xero.
 *
 * Each successful charge is tracked once (one row per charge, unique by subscription and payment key), with a row per
 * organisation that records each Xero ID as soon as it's created. Sending happens in a queue job that resumes from
 * whatever an organisation already has, so retries, reconcile runs and manual sends never repeat a step that worked.
 */
class SubscriptionPayments extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_BEFORE_SEND_SUBSCRIPTION_PAYMENT = 'beforeSendSubscriptionPayment';
    public const EVENT_AFTER_SEND_SUBSCRIPTION_PAYMENT = 'afterSendSubscriptionPayment';
    public const EVENT_BEFORE_CREATE_SUBSCRIPTION_CONTACT = 'beforeCreateSubscriptionContact';
    public const EVENT_BEFORE_CREATE_SUBSCRIPTION_INVOICE = 'beforeCreateSubscriptionInvoice';
    public const EVENT_BEFORE_CREATE_SUBSCRIPTION_PAYMENT = 'beforeCreateSubscriptionPayment';

    // Short delays give a gateway time to finish saving the subscription before anything reads it.
    public const SEND_DELAY = 10;
    public const RECONCILE_DELAY = 300;
    public const DEFAULT_RETRY_AFTER = 60;

    // Seconds before a send that hasn't finished is treated as lost, so checking for missed payments queues it again.
    public const STALLED_AFTER = 3600;

    // Times a failed send is tried before checking for missed payments stops retrying it.
    public const MAX_AUTOMATIC_ATTEMPTS = 5;


    // Public Methods
    // =========================================================================

    /**
     * Records a payment Commerce has received and queues it for Xero.
     *
     * Commerce fires this event in the gateway's webhook request before it saves the subscription's next payment
     * date, so nothing here may throw.
     */
    public function handleReceivePayment(CommerceSubscriptionPaymentEvent $event): void
    {
        try {
            $this->capturePayment($event->subscription, $event->payment, $event->paidUntil);
        } catch (Throwable $e) {
            Xero::error('Unable to record a payment for subscription #{id} to send to Xero: “{message}” {file}:{line}', [
                'id' => $event->subscription->id ?? '',
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
        }
    }

    /**
     * Checks a new subscription's payments a few minutes after it starts.
     *
     * Stripe can report the first payment before the subscription is saved, in which case the gateway drops it, so
     * this catches anything the payment event missed.
     */
    public function handleCreateSubscription(SubscriptionEvent $event): void
    {
        try {
            if (!$event->subscription->id || !$this->getSendingOrganisations()) {
                return;
            }

            Craft::$app->getQueue()->delay(self::RECONCILE_DELAY)->push(new ReconcileSubscriptionPayments([
                'subscriptionId' => $event->subscription->id,
                'refresh' => true,
            ]));
        } catch (Throwable $e) {
            Xero::error('Unable to queue a check of subscription #{id}’s payments: “{message}” {file}:{line}', [
                'id' => $event->subscription->id ?? '',
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
        }
    }

    /**
     * Records refunds the Commerce Stripe gateway hears about, which Commerce itself never reports for subscriptions.
     */
    public function handleStripeWebhook(Event $event): void
    {
        try {
            $data = $event->webhookData ?? [];

            if (($data['type'] ?? null) !== 'charge.refunded') {
                return;
            }

            $charge = $data['data']['object'] ?? [];

            if (!empty($charge['id'])) {
                $this->recordRefund((string)$charge['id'], (int)($charge['amount_refunded'] ?? 0), (string)($charge['currency'] ?? ''));
            }
        } catch (Throwable $e) {
            Xero::error('Unable to record a Stripe refund for Xero: “{message}” {file}:{line}', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
        }
    }

    public function getSendingOrganisations(): array
    {
        return array_values(array_filter(Xero::$plugin->getOrganisations()->getAllEnabledOrganisations(), fn(Organisation $organisation) => $organisation->isSendingSubscriptionPayments()));
    }

    public function isSubscriptionExcluded(Subscription $subscription): bool
    {
        $excludedGateways = Xero::$plugin->getSettings()->excludedGateways;

        if (!$excludedGateways) {
            return false;
        }

        $gateway = $subscription->getGateway();

        return $gateway && in_array($gateway->handle, $excludedGateways, true);
    }

    /**
     * Whether a payment should go to Xero. Failed charges and free trials move no money, so they're never sent.
     */
    public function isPaymentEligible(Subscription $subscription, CommerceSubscriptionPayment $payment): bool
    {
        return $subscription->id &&
            $payment->paid &&
            $payment->paymentAmount > 0 &&
            !$this->isSubscriptionExcluded($subscription);
    }

    public function getSource(Subscription $subscription, CommerceSubscriptionPayment $payment): SubscriptionSourceInterface
    {
        foreach ([new CommerceStripeSource(), new CommerceGenericSource()] as $source) {
            if ($source->supportsPayment($subscription, $payment)) {
                return $source;
            }
        }

        return new CommerceGenericSource();
    }

    /**
     * Tracks a gateway payment for each organisation sending subscription payments, and queues it to send.
     *
     * Organisations only take payments made since they turned sending on, unless `$since` reaches further back.
     * Returns the tracked payment, or null when no organisation takes it.
     */
    public function capturePayment(Subscription $subscription, CommerceSubscriptionPayment $payment, ?DateTime $paidUntil = null, ?DateTime $since = null): ?SubscriptionPayment
    {
        return $this->_capturePayment($subscription, $payment, $paidUntil, $since)['payment'];
    }

    public function reconcileSubscription(Subscription $subscription, ?DateTime $since = null, bool $refresh = false): int
    {
        if (!$this->getSendingOrganisations() || $this->isSubscriptionExcluded($subscription)) {
            return 0;
        }

        $gateway = $subscription->getGateway();

        if (!$gateway) {
            return 0;
        }

        // Stripe stores invoices it missed when the payment history is refreshed, such as a first payment it dropped.
        if ($refresh) {
            try {
                $gateway->refreshPaymentHistory($subscription);
            } catch (Throwable $e) {
                Xero::error('Unable to refresh the payment history for subscription #{id}: “{message}”', [
                    'id' => $subscription->id,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $queued = 0;

        foreach ($subscription->getAllPayments() as $payment) {
            if ($since && $payment->paymentDate < $since) {
                continue;
            }

            // One payment that can't be tracked shouldn't stop the subscription's other payments being checked.
            try {
                if ($this->_capturePayment($subscription, $payment, null, $since)['queued']) {
                    $queued++;
                }
            } catch (Throwable $e) {
                Xero::error('Unable to check payment “{reference}” for subscription #{id}: “{message}” {file}:{line}', [
                    'reference' => $payment->paymentReference,
                    'id' => $subscription->id,
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);
            }
        }

        return $queued;
    }

    /**
     * Checks every subscription that could have payments to send, and returns how many payments were queued.
     *
     * A subscription that can't be checked, such as one whose gateway was removed, is logged and added to `$errors`
     * by subscription ID, and the rest are still checked.
     */
    public function reconcile(?DateTime $since = null, bool $refresh = false, array &$errors = []): int
    {
        $organisations = $this->getSendingOrganisations();

        if (!$organisations) {
            return 0;
        }

        // Nothing is sent from before the earliest date an organisation turned sending on, so skip subscriptions that ended before it.
        $earliest = $since;

        if (!$earliest) {
            $dates = array_filter(array_map(fn(Organisation $organisation) => $organisation->subscriptionsEnabledDate, $organisations));
            $earliest = $dates ? min($dates) : null;
        }

        $queued = 0;
        $query = Subscription::find()->status(null)->orderBy(['commerce_subscriptions.id' => SORT_ASC]);

        foreach (Db::each($query) as $subscription) {
            /* @var Subscription $subscription */
            if ($earliest && $subscription->isExpired && $subscription->dateExpired && $subscription->dateExpired < $earliest) {
                continue;
            }

            try {
                $queued += $this->reconcileSubscription($subscription, $since, $refresh);
            } catch (Throwable $e) {
                $errors[$subscription->id] = $e->getMessage();

                Xero::error('Unable to check subscription #{id} for payments to send: “{message}” {file}:{line}', [
                    'id' => $subscription->id,
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);
            }
        }

        return $queued;
    }

    /**
     * Adds a send row for each organisation sending subscription payments, even for payments made before it turned
     * sending on, for when someone asks to send a payment by hand.
     */
    public function addAllOrganisations(SubscriptionPayment $payment): int
    {
        return $this->_addOrganisationRows($payment, $this->getSendingOrganisations());
    }

    public function queueSend(SubscriptionPayment $payment, int $delay = 0): void
    {
        $job = new SendSubscriptionPaymentToXero([
            'subscriptionPaymentId' => $payment->id,
        ]);

        if ($delay) {
            Craft::$app->getQueue()->delay($delay)->push($job);
        } else {
            Craft::$app->getQueue()->push($job);
        }
    }

    /**
     * Sends a tracked payment to each of its organisations, resuming from the steps each one has already finished.
     *
     * Returns the outcome so the caller can retry: `failed` holds error messages by organisation name, `retryAfter`
     * is set when Xero's rate limit was hit, and `locked` when another process is sending this payment.
     */
    public function sendPayment(SubscriptionPayment $payment): array
    {
        $result = ['sent' => 0, 'failed' => [], 'retryAfter' => null, 'locked' => false];

        $mutex = Craft::$app->getMutex();
        $lockName = 'commerce-xero:subscription-payment:' . $payment->id;

        if (!$mutex->acquire($lockName, 5)) {
            $result['locked'] = true;

            return $result;
        }

        try {
            $subscription = $payment->getSubscription();

            if (!$subscription) {
                $result['failed'][] = Craft::t('commerce-xero', 'The subscription for this payment no longer exists.');

                return $result;
            }

            $payment->resetOrganisationRows();

            foreach ($payment->getOrganisationRows() as $row) {
                if ($row->getIsSent()) {
                    continue;
                }

                $organisation = $row->getOrganisation();

                if (!$organisation || !$organisation->isSendingSubscriptionPayments()) {
                    $row->status = SubscriptionPaymentOrganisation::STATUS_SKIPPED;
                    $row->error = Craft::t('commerce-xero', 'This organisation isn’t sending subscription payments to Xero.');
                    $this->saveOrganisationRow($row);

                    continue;
                }

                $outcome = $this->_sendToOrganisation($payment, $subscription, $organisation, $row);

                if ($outcome['status'] === SubscriptionPaymentOrganisation::STATUS_SENT) {
                    $result['sent']++;
                } elseif ($outcome['status'] === SubscriptionPaymentOrganisation::STATUS_FAILED) {
                    $result['failed'][$organisation->getName()] = $outcome['error'];
                } elseif ($outcome['status'] === 'rateLimited') {
                    $result['retryAfter'] = max($result['retryAfter'] ?? 0, $outcome['retryAfter']);
                }
            }
        } finally {
            $mutex->release($lockName);
        }

        return $result;
    }

    public function recordRefund(string $chargeId, int $amountRefunded, string $currency): int
    {
        $updated = 0;

        foreach ($this->_createPaymentQuery()->where(['reference' => $chargeId])->all() as $row) {
            $payment = new SubscriptionPayment($row);
            $divisor = 10 ** $this->_getSubunits(strtoupper($currency) ?: (string)$payment->currency);

            Db::update('{{%xero_subscription_payments}}', [
                'refundedAmount' => $amountRefunded / $divisor,
            ], ['id' => $payment->id]);

            Xero::info('Stripe charge {charge} for subscription payment #{id} was refunded. Refunds aren’t sent to Xero.', [
                'charge' => $chargeId,
                'id' => $payment->id,
            ]);

            $updated++;
        }

        return $updated;
    }

    public function getPaymentById(int $id): ?SubscriptionPayment
    {
        $row = $this->_createPaymentQuery()->where(['id' => $id])->one();

        return $row ? new SubscriptionPayment($row) : null;
    }

    public function getPaymentByKey(int $subscriptionId, string $paymentKey): ?SubscriptionPayment
    {
        $row = $this->_createPaymentQuery()->where(['subscriptionId' => $subscriptionId, 'paymentKey' => $paymentKey])->one();

        return $row ? new SubscriptionPayment($row) : null;
    }

    public function getPaymentsBySubscriptionId(int $subscriptionId): array
    {
        $rows = $this->_createPaymentQuery()
            ->where(['subscriptionId' => $subscriptionId])
            ->orderBy(['paymentDate' => SORT_DESC, 'id' => SORT_DESC])
            ->all();

        return array_map(fn(array $row) => new SubscriptionPayment($row), $rows);
    }

    public function getOrganisationRowsByPaymentId(int $subscriptionPaymentId): array
    {
        $rows = (new Query())
            ->select([
                'id',
                'subscriptionPaymentId',
                'organisationId',
                'status',
                'xeroContactId',
                'xeroInvoiceId',
                'xeroInvoiceNumber',
                'xeroPaymentId',
                'xeroCreditNoteId',
                'error',
                'attempts',
                'dateSent',
                'dateCreated',
                'dateUpdated',
                'uid',
            ])
            ->from(['{{%xero_subscription_payment_organisations}}'])
            ->where(['subscriptionPaymentId' => $subscriptionPaymentId])
            ->orderBy(['id' => SORT_ASC])
            ->all();

        return array_map(fn(array $row) => new SubscriptionPaymentOrganisation($row), $rows);
    }

    public function saveOrganisationRow(SubscriptionPaymentOrganisation $row): void
    {
        Db::update('{{%xero_subscription_payment_organisations}}', [
            'status' => $row->status,
            'xeroContactId' => $row->xeroContactId,
            'xeroInvoiceId' => $row->xeroInvoiceId,
            'xeroInvoiceNumber' => $row->xeroInvoiceNumber,
            'xeroPaymentId' => $row->xeroPaymentId,
            'xeroCreditNoteId' => $row->xeroCreditNoteId,
            'error' => $row->error !== null ? mb_substr($row->error, 0, 2000) : null,
            'attempts' => $row->attempts,
            'dateSent' => Db::prepareDateForDb($row->dateSent),
            'uid' => $row->uid,
        ], ['id' => $row->id]);
    }


    // Private Methods
    // =========================================================================

    private function _capturePayment(Subscription $subscription, CommerceSubscriptionPayment $payment, ?DateTime $paidUntil, ?DateTime $since): array
    {
        $result = ['payment' => null, 'queued' => false];

        if (!$this->isPaymentEligible($subscription, $payment)) {
            return $result;
        }

        $trackedPayment = $this->getSource($subscription, $payment)->createPayment($subscription, $payment, $paidUntil);
        $organisations = $this->_getOrganisationsForPayment($trackedPayment, $since);
        $existing = $this->getPaymentByKey($subscription->id, $trackedPayment->paymentKey);

        if (!$organisations) {
            $result['payment'] = $existing;

            return $result;
        }

        $trackedPayment = $existing ?? $this->_insertPayment($trackedPayment);
        $result['payment'] = $trackedPayment;

        // A payment that's already tracked only needs sending again for an organisation that turned sending on since,
        // or one whose send stalled or failed, such as when its queue job was removed.
        if ($this->_addOrganisationRows($trackedPayment, $organisations) || $this->_hasStalledRows($trackedPayment, $organisations)) {
            $this->queueSend($trackedPayment, self::SEND_DELAY);
            $result['queued'] = true;
        }

        return $result;
    }

    private function _hasStalledRows(SubscriptionPayment $payment, array $organisations): bool
    {
        $organisationIds = array_map(fn(Organisation $organisation) => $organisation->id, $organisations);
        $cutoff = new DateTime('-' . self::STALLED_AFTER . ' seconds');

        foreach ($payment->getOrganisationRows() as $row) {
            // Recent rows may still have a send job waiting in the queue.
            if (!in_array($row->organisationId, $organisationIds, false) || !$row->dateUpdated || $row->dateUpdated > $cutoff) {
                continue;
            }

            if ($row->status === SubscriptionPaymentOrganisation::STATUS_PENDING) {
                return true;
            }

            // Stop retrying sends that keep failing, such as from an account code Xero rejects, until someone retries by hand.
            if ($row->status === SubscriptionPaymentOrganisation::STATUS_FAILED && $row->attempts < self::MAX_AUTOMATIC_ATTEMPTS) {
                return true;
            }
        }

        return false;
    }

    private function _getOrganisationsForPayment(SubscriptionPayment $payment, ?DateTime $since): array
    {
        $organisations = [];

        foreach ($this->getSendingOrganisations() as $organisation) {
            $from = $since ?? $organisation->subscriptionsEnabledDate;

            if (!$from || !$payment->paymentDate || $payment->paymentDate >= $from) {
                $organisations[] = $organisation;
            }
        }

        return $organisations;
    }

    private function _insertPayment(SubscriptionPayment $payment): SubscriptionPayment
    {
        $db = Craft::$app->getDb();

        try {
            // Run the insert in its own transaction, which is a savepoint inside the webhook's, so a duplicate key
            // doesn't abort the gateway's work on PostgreSQL.
            $db->transaction(function() use ($db, $payment) {
                Db::insert('{{%xero_subscription_payments}}', [
                    'subscriptionId' => $payment->subscriptionId,
                    'gatewayId' => $payment->gatewayId,
                    'paymentKey' => $payment->paymentKey,
                    'source' => $payment->source,
                    'reference' => $payment->reference,
                    'invoiceNumber' => $payment->invoiceNumber,
                    'amount' => $payment->amount,
                    'amountPaid' => $payment->amountPaid,
                    'currency' => $payment->currency,
                    'paymentDate' => Db::prepareDateForDb($payment->paymentDate),
                    'data' => Json::encode($payment->getData()),
                ]);

                $payment->id = (int)$db->getLastInsertID('{{%xero_subscription_payments}}');

                // Payments without a gateway invoice number get one from their ID, so every retry uses the same number.
                if (!$payment->invoiceNumber) {
                    Db::update('{{%xero_subscription_payments}}', [
                        'invoiceNumber' => 'SUB-' . $payment->id,
                    ], ['id' => $payment->id]);
                }
            });
        } catch (IntegrityException) {
            // Another request tracked the same charge first, such as a repeated webhook.
            $existing = $this->getPaymentByKey($payment->subscriptionId, $payment->paymentKey);

            if ($existing) {
                return $existing;
            }

            throw new Exception("Unable to track subscription payment “{$payment->paymentKey}”.");
        }

        return $this->getPaymentById($payment->id);
    }

    private function _addOrganisationRows(SubscriptionPayment $payment, array $organisations): int
    {
        $existingIds = array_map(fn(SubscriptionPaymentOrganisation $row) => $row->organisationId, $payment->getOrganisationRows());
        $added = 0;

        foreach ($organisations as $organisation) {
            if (in_array($organisation->id, $existingIds, false)) {
                continue;
            }

            try {
                Craft::$app->getDb()->transaction(function() use ($payment, $organisation) {
                    Db::insert('{{%xero_subscription_payment_organisations}}', [
                        'subscriptionPaymentId' => $payment->id,
                        'organisationId' => $organisation->id,
                        'status' => SubscriptionPaymentOrganisation::STATUS_PENDING,
                    ]);
                });

                $added++;
            } catch (IntegrityException) {
                // Another request added this organisation first.
            }
        }

        $payment->resetOrganisationRows();

        return $added;
    }

    private function _sendToOrganisation(SubscriptionPayment $payment, Subscription $subscription, Organisation $organisation, SubscriptionPaymentOrganisation $row): array
    {
        // Fire a 'beforeSendSubscriptionPayment' event
        $event = new SendSubscriptionPaymentEvent([
            'organisation' => $organisation,
            'subscription' => $subscription,
            'subscriptionPayment' => $payment,
            'sendStatus' => $row,
        ]);

        $row->attempts++;

        try {
            // An error from an event handler fails this organisation's send without stopping the others.
            $this->trigger(self::EVENT_BEFORE_SEND_SUBSCRIPTION_PAYMENT, $event);

            if (!$event->isValid) {
                $row->attempts--;
                $row->status = SubscriptionPaymentOrganisation::STATUS_SKIPPED;
                $row->error = null;
                $this->saveOrganisationRow($row);

                Xero::info('Skipping subscription payment #{id} for Xero organisation `{org}`, as a beforeSendSubscriptionPayment event cancelled it.', [
                    'id' => $payment->id,
                    'org' => $organisation->getName(),
                ]);

                return ['status' => SubscriptionPaymentOrganisation::STATUS_SKIPPED];
            }

            // Each Xero ID is saved as soon as Xero returns it, so a retry skips the steps that already worked.
            if (!$row->xeroContactId) {
                $contact = $this->_findOrCreateContact($organisation, $subscription, $payment, $row);

                if (empty($contact['ContactID'])) {
                    throw new Exception('Xero didn’t return a contact.');
                }

                $row->xeroContactId = $contact['ContactID'];
                $this->saveOrganisationRow($row);
            }

            if (!$row->xeroInvoiceId) {
                $invoice = $this->_createInvoice($organisation, $subscription, $payment, $row);

                if (empty($invoice['InvoiceID'])) {
                    throw new Exception('Xero didn’t return an invoice.');
                }

                $row->xeroInvoiceId = $invoice['InvoiceID'];
                $row->xeroInvoiceNumber = $invoice['InvoiceNumber'] ?? $payment->invoiceNumber;
                $this->saveOrganisationRow($row);
            }

            if (!$row->xeroPaymentId && $this->_shouldCreatePayment($organisation, $payment)) {
                $xeroPayment = $this->_createPayment($organisation, $subscription, $payment, $row);

                if (empty($xeroPayment['PaymentID'])) {
                    throw new Exception('Xero didn’t return a payment.');
                }

                $row->xeroPaymentId = $xeroPayment['PaymentID'];
            }

            $row->status = SubscriptionPaymentOrganisation::STATUS_SENT;
            $row->error = null;
            $row->dateSent = new DateTime();
            $this->saveOrganisationRow($row);

            Xero::info('Sent subscription payment #{id} to Xero organisation `{org}`.', [
                'id' => $payment->id,
                'org' => $organisation->getName(),
            ]);
        } catch (Throwable $e) {
            $error = $this->_getErrorDetails($e);

            // Xero's rate limit isn't a failure, so the job waits and tries again without counting the attempt.
            if ($error['status'] === 429) {
                $retryAfter = $error['retryAfter'] ?: self::DEFAULT_RETRY_AFTER;

                $row->attempts--;
                $row->error = Craft::t('commerce-xero', 'Xero’s rate limit was reached. Sending will try again in {seconds} seconds.', ['seconds' => $retryAfter]);
                $this->saveOrganisationRow($row);

                Xero::info('Xero rate limit reached sending subscription payment #{id} to `{org}`. Retrying in {seconds} seconds.', [
                    'id' => $payment->id,
                    'org' => $organisation->getName(),
                    'seconds' => $retryAfter,
                ]);

                return ['status' => 'rateLimited', 'retryAfter' => $retryAfter];
            }

            // Xero created nothing when it rejects a request outright, so the next attempt can use new idempotency keys.
            // Reusing them would replay this rejection even after its cause is fixed.
            if ($error['status'] >= 400 && $error['status'] < 500) {
                $row->uid = StringHelper::UUID();
            }

            $row->status = SubscriptionPaymentOrganisation::STATUS_FAILED;
            $row->error = $error['message'];
            $this->saveOrganisationRow($row);

            Xero::error('Unable to send subscription payment #{id} to Xero organisation `{org}`: “{message}” {file}:{line}', [
                'id' => $payment->id,
                'org' => $organisation->getName(),
                'message' => $error['body'] ?: $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return ['status' => SubscriptionPaymentOrganisation::STATUS_FAILED, 'error' => $error['message']];
        }

        // Fire an 'afterSendSubscriptionPayment' event
        if ($this->hasEventHandlers(self::EVENT_AFTER_SEND_SUBSCRIPTION_PAYMENT)) {
            // The payment is already in Xero, so an error from an event handler is logged without marking it failed.
            try {
                $this->trigger(self::EVENT_AFTER_SEND_SUBSCRIPTION_PAYMENT, new SendSubscriptionPaymentEvent([
                    'organisation' => $organisation,
                    'subscription' => $subscription,
                    'subscriptionPayment' => $payment,
                    'sendStatus' => $row,
                ]));
            } catch (Throwable $e) {
                Xero::error('An afterSendSubscriptionPayment event handler failed for subscription payment #{id}: “{message}” {file}:{line}', [
                    'id' => $payment->id,
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);
            }
        }

        return ['status' => SubscriptionPaymentOrganisation::STATUS_SENT];
    }

    private function _findOrCreateContact(Organisation $organisation, Subscription $subscription, SubscriptionPayment $payment, SubscriptionPaymentOrganisation $row): array
    {
        $service = Xero::$plugin->getService();
        $user = $subscription->getSubscriber();
        $customer = $payment->getData()['customer'] ?? [];
        $email = $user?->email ?: ($customer['email'] ?? null);

        $contact = $email ? $service->getContactByEmail($organisation, $email) : [];

        if ($contact) {
            return $contact;
        }

        $newContact = [
            'Name' => ($user?->getName() ?: ($customer['name'] ?? null)) ?: $email,
            'FirstName' => $user?->firstName,
            'LastName' => $user?->lastName,
            'EmailAddress' => $email,
        ];

        // Addresses are only set on new contacts, so changes made to a contact in Xero are kept.
        if ($addresses = $this->_getContactAddresses($user, $customer)) {
            $newContact['Addresses'] = $addresses;
        }

        // Fire a 'beforeCreateSubscriptionContact' event
        $event = new SubscriptionContactEvent([
            'organisation' => $organisation,
            'subscription' => $subscription,
            'subscriptionPayment' => $payment,
            'contact' => $newContact,
        ]);
        $this->trigger(self::EVENT_BEFORE_CREATE_SUBSCRIPTION_CONTACT, $event);

        return $service->postContact($organisation, $event->contact, $this->_getIdempotencyKey($row, 'contact'));
    }

    private function _getContactAddresses(?User $user, array $customer): array
    {
        $service = Xero::$plugin->getService();
        $addresses = [];

        // Use the subscriber's primary Commerce addresses, falling back to the address the gateway has for the customer.
        $billingAddress = $user && $user->canGetProperty('primaryBillingAddress') ? $user->getPrimaryBillingAddress() : null;
        $shippingAddress = $user && $user->canGetProperty('primaryShippingAddress') ? $user->getPrimaryShippingAddress() : null;

        if ($billingAddress) {
            $addresses[] = $service->formatContactAddress('POBOX', $billingAddress);
        } elseif (!empty($customer['address'])) {
            $addresses[] = $this->_formatGatewayAddress('POBOX', $customer['address'], $customer['name'] ?? null);
        }

        if ($shippingAddress) {
            $addresses[] = $service->formatContactAddress('STREET', $shippingAddress);
        } elseif (!empty($customer['shippingAddress'])) {
            $addresses[] = $this->_formatGatewayAddress('STREET', $customer['shippingAddress'], $customer['name'] ?? null);
        }

        return array_values(array_filter($addresses, fn(array $address) => count($address) > 1));
    }

    private function _formatGatewayAddress(string $addressType, array $address, ?string $name): array
    {
        $contactAddress = [
            'AddressType' => $addressType,
            'AddressLine1' => $address['line1'] ?? null,
            'AddressLine2' => $address['line2'] ?? null,
            'City' => $address['city'] ?? null,
            'Region' => $address['state'] ?? null,
            'PostalCode' => $address['postal_code'] ?? null,
            'AttentionTo' => $name,
        ];

        if (!empty($address['country'])) {
            try {
                $contactAddress['Country'] = Craft::$app->getAddresses()->getCountryRepository()->get(strtoupper($address['country']))->getName();
            } catch (Throwable) {
                $contactAddress['Country'] = $address['country'];
            }
        }

        return array_filter($contactAddress, fn($value) => $value !== null && $value !== '');
    }

    private function _createInvoice(Organisation $organisation, Subscription $subscription, SubscriptionPayment $payment, SubscriptionPaymentOrganisation $row): array
    {
        $service = Xero::$plugin->getService();
        $data = $payment->getData();
        $lineAmountTypes = $organisation->subscriptionLineItemTax ?: 'Inclusive';

        // Without tax from the gateway, the amount charged is the whole price. Sending it as exclusive would have Xero
        // add tax on top, so the invoice would be more than the subscriber paid.
        if ($lineAmountTypes === 'Exclusive' && empty($data['taxReported'])) {
            $lineAmountTypes = 'Inclusive';

            Xero::info('Sending subscription payment #{id} with tax-inclusive lines, as its gateway didn’t report tax.', [
                'id' => $payment->id,
            ]);
        }

        $exclusive = $lineAmountTypes === 'Exclusive';
        $noTax = $lineAmountTypes === 'NoTax';
        $accountCode = $organisation->getSubscriptionAccount($subscription->planId);
        $date = $this->_formatDate($payment->paymentDate);

        $invoice = [
            'Type' => 'ACCREC',
            'Status' => $organisation->accountInvoiceStatus ?: 'AUTHORISED',
            'Contact' => [
                'ContactID' => $row->xeroContactId,
            ],
            'LineAmountTypes' => $lineAmountTypes,
            'CurrencyCode' => $payment->currency,
            'InvoiceNumber' => $payment->invoiceNumber,
            'Reference' => $subscription->reference,
            'SentToContact' => true,
            'Date' => $date,
            'DueDate' => $date,
            'LineItems' => [],
        ];

        $discount = 0.0;

        foreach ($data['lines'] ?? [] as $line) {
            $tax = $line['tax'] ?? null;

            // Exclusive lines are sent without tax, and Xero adds the tax amount. Inclusive lines include it, and No
            // Tax lines include it as part of the price, since the customer still paid it.
            $lineDiscount = (float)($exclusive ? ($line['discountExcludingTax'] ?? 0) : ($line['discount'] ?? 0));
            $lineAmount = (float)$line['net'] + ($exclusive || $tax === null ? 0 : (float)$tax) + $lineDiscount;
            [$quantity, $unitAmount] = $this->_getQuantityAndUnitAmount((int)($line['quantity'] ?? 1), $lineAmount);

            $lineItem = [
                'Description' => $line['description'] ?? $subscription->getPlanName(),
                'Quantity' => $quantity,
                'UnitAmount' => $service->formatAmount($unitAmount),
                'AccountCode' => $accountCode,
            ];

            if (!$noTax) {
                if ($organisation->subscriptionTaxType) {
                    $lineItem['TaxType'] = $organisation->subscriptionTaxType;
                }

                // Send the gateway's tax so Xero matches it to the cent. Without it, Xero works out tax from the tax rate.
                if ($tax !== null && !empty($data['taxReported'])) {
                    $lineItem['TaxAmount'] = $service->formatAmount((float)$tax);
                }
            }

            $invoice['LineItems'][] = $lineItem;
            $discount += $lineDiscount;
        }

        // Discounts are taken off the lines above and recorded as one line, as orders do.
        if (round($discount, 2) > 0) {
            $discountLine = [
                'Description' => Craft::t('commerce-xero', 'Discount'),
                'Quantity' => 1,
                'UnitAmount' => $service->formatAmount(-$discount),
                'AccountCode' => $organisation->accountDiscounts ?: $accountCode,
            ];

            if (!$noTax) {
                $discountLine['TaxType'] = 'NONE';
            }

            $invoice['LineItems'][] = $discountLine;
        }

        // Fire a 'beforeCreateSubscriptionInvoice' event
        $event = new SubscriptionInvoiceEvent([
            'organisation' => $organisation,
            'subscription' => $subscription,
            'subscriptionPayment' => $payment,
            'invoice' => $invoice,
        ]);
        $this->trigger(self::EVENT_BEFORE_CREATE_SUBSCRIPTION_INVOICE, $event);

        try {
            return $service->postInvoice($organisation, $event->invoice, $this->_getIdempotencyKey($row, 'invoice'));
        } catch (Throwable $e) {
            $invoiceNumber = $event->invoice['InvoiceNumber'] ?? null;

            // An invoice with this number already exists, such as from an earlier attempt whose response was lost.
            if ($invoiceNumber && $this->_isDuplicateInvoiceNumberError($e)) {
                $existing = $service->getSalesInvoiceByNumber($organisation, $invoiceNumber);

                if ($existing && $this->_isSameInvoice($existing, $event->invoice)) {
                    Xero::info('Using the existing Xero invoice {number} for subscription payment #{id}.', [
                        'number' => $invoiceNumber,
                        'id' => $payment->id,
                    ]);

                    return $existing;
                }

                // Another charge has this number, such as from another site or an earlier install sending to this organisation.
                if ($existing) {
                    throw new Exception(Craft::t('commerce-xero', 'Xero already has invoice {number} for a different charge.', ['number' => $invoiceNumber]));
                }
            }

            throw $e;
        }
    }

    private function _shouldCreatePayment(Organisation $organisation, SubscriptionPayment $payment): bool
    {
        if (!$organisation->createPayments || $payment->amountPaid <= 0) {
            return false;
        }

        // Xero only takes payments on approved invoices.
        if (($organisation->accountInvoiceStatus ?: 'AUTHORISED') !== 'AUTHORISED') {
            Xero::info('Skipping the payment for subscription payment #{id}, as Xero only takes payments on Authorised invoices.', [
                'id' => $payment->id,
            ]);

            return false;
        }

        return true;
    }

    private function _createPayment(Organisation $organisation, Subscription $subscription, SubscriptionPayment $payment, SubscriptionPaymentOrganisation $row): array
    {
        if ($payment->getIsPartlyPaid()) {
            Xero::info('Subscription payment #{id} paid {paid} of its {amount} total, such as from a customer credit balance, so its Xero invoice is part paid.', [
                'id' => $payment->id,
                'paid' => $payment->amountPaid,
                'amount' => $payment->amount,
            ]);
        }

        $xeroPayment = [
            'Invoice' => [
                'InvoiceID' => $row->xeroInvoiceId,
            ],
            'Account' => [
                'Code' => $organisation->accountReceivable,
            ],
            'Date' => $this->_formatDate($payment->paymentDate),
            'Amount' => Xero::$plugin->getService()->formatAmount($payment->amountPaid),
            'Reference' => $payment->reference,
        ];

        // Fire a 'beforeCreateSubscriptionPayment' event
        $event = new SubscriptionPaymentEvent([
            'organisation' => $organisation,
            'subscription' => $subscription,
            'subscriptionPayment' => $payment,
            'payment' => $xeroPayment,
        ]);
        $this->trigger(self::EVENT_BEFORE_CREATE_SUBSCRIPTION_PAYMENT, $event);

        return Xero::$plugin->getService()->postPayment($organisation, $event->payment, $this->_getIdempotencyKey($row, 'payment'));
    }

    private function _getQuantityAndUnitAmount(int $quantity, float $lineAmount): array
    {
        $quantity = max($quantity, 1);
        $unitAmount = round($lineAmount / $quantity, 2);

        // Xero rounds each line to the cent, so a quantity that doesn't divide evenly is sent as one line of the total.
        if (round($unitAmount * $quantity, 2) !== round($lineAmount, 2)) {
            return [1, $lineAmount];
        }

        return [$quantity, $unitAmount];
    }

    private function _getIdempotencyKey(SubscriptionPaymentOrganisation $row, string $step): string
    {
        return 'commerce-xero-' . $row->uid . '-' . $step;
    }

    private function _formatDate(?DateTime $date): string
    {
        $date = $date ? clone $date : new DateTime();

        // Xero takes dates without a time, so use the date where the site is.
        return $date->setTimezone(new DateTimeZone(Craft::$app->getTimeZone()))->format('Y-m-d');
    }

    /**
     * Whether an invoice found in Xero by its number is the one this payment would create, so an earlier attempt
     * whose response was lost can be picked up without taking over another charge's invoice.
     */
    private function _isSameInvoice(array $existing, array $invoice): bool
    {
        $existingDate = substr((string)($existing['DateString'] ?? ''), 0, 10);

        return ($existing['Contact']['ContactID'] ?? null) === ($invoice['Contact']['ContactID'] ?? null) &&
            (string)($existing['Reference'] ?? '') === (string)($invoice['Reference'] ?? '') &&
            ($existing['CurrencyCode'] ?? null) === ($invoice['CurrencyCode'] ?? null) &&
            $existingDate === substr((string)($invoice['Date'] ?? ''), 0, 10);
    }

    private function _isDuplicateInvoiceNumberError(Throwable $e): bool
    {
        $error = $this->_getErrorDetails($e);

        return $error['status'] === 400 && stripos($error['body'], 'must be unique') !== false;
    }

    /**
     * Reads the status, body, retry delay and a readable message from a failed Xero request.
     */
    private function _getErrorDetails(Throwable $e): array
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

    private function _getSubunits(string $currency): int
    {
        try {
            return (int)Commerce::getInstance()->getCurrencies()->getSubunitFor($currency);
        } catch (Throwable) {
            return 2;
        }
    }

    private function _createPaymentQuery(): Query
    {
        return (new Query())
            ->select([
                'id',
                'subscriptionId',
                'gatewayId',
                'paymentKey',
                'source',
                'reference',
                'invoiceNumber',
                'amount',
                'amountPaid',
                'currency',
                'paymentDate',
                'refundedAmount',
                'data',
                'dateCreated',
                'dateUpdated',
                'uid',
            ])
            ->from(['{{%xero_subscription_payments}}']);
    }
}
