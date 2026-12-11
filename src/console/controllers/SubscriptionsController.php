<?php
namespace verbb\xero\console\controllers;

use verbb\xero\Xero;

use craft\console\Controller;
use craft\helpers\Console;
use craft\helpers\DateTimeHelper;

use yii\console\ExitCode;

use craft\commerce\elements\Subscription;

/**
 * Manages Commerce subscription payments for Xero.
 */
class SubscriptionsController extends Controller
{
    // Properties
    // =========================================================================

    /**
     * @var int|null The ID of a tracked subscription payment, as shown on the subscription’s page.
     */
    public ?int $paymentId = null;

    /**
     * @var int|null The ID of a single subscription to check.
     */
    public ?int $subscriptionId = null;

    /**
     * @var string|null Check payments made on or after this date, even before an organisation turned on sending subscription payments.
     */
    public ?string $since = null;

    /**
     * @var bool Whether to refresh each subscription’s payment history from the gateway first.
     */
    public bool $refresh = false;


    // Public Methods
    // =========================================================================

    public function options($actionID): array
    {
        $options = parent::options($actionID);

        switch ($actionID) {
            case 'send':
                $options[] = 'paymentId';

                break;
            case 'reconcile':
                $options[] = 'subscriptionId';
                $options[] = 'since';
                $options[] = 'refresh';

                break;
        }

        return $options;
    }

    /**
     * Sends a tracked subscription payment to Xero, resuming where any earlier attempt stopped.
     */
    public function actionSend(): int
    {
        if (!$this->paymentId) {
            $this->stderr('You must provide a --payment-id option.' . PHP_EOL, Console::FG_RED);

            return ExitCode::UNSPECIFIED_ERROR;
        }

        $service = Xero::$plugin->getSubscriptionPayments();
        $payment = $service->getPaymentById($this->paymentId);

        if (!$payment) {
            $this->stderr('Unable to find subscription payment #' . $this->paymentId . '.' . PHP_EOL, Console::FG_RED);

            return ExitCode::UNSPECIFIED_ERROR;
        }

        // Sending by hand includes every organisation sending subscription payments, whenever it turned sending on.
        $service->addAllOrganisations($payment);
        $result = $service->sendPayment($payment);

        if ($result['locked']) {
            $this->stderr('Subscription payment #' . $payment->id . ' is already being sent. Try again shortly.' . PHP_EOL, Console::FG_YELLOW);

            return ExitCode::TEMPFAIL;
        }

        if ($result['retryAfter']) {
            $service->queueSend($payment, $result['retryAfter']);
            $this->stdout('Xero’s rate limit was reached, so the rest of subscription payment #' . $payment->id . ' was queued to send in ' . $result['retryAfter'] . ' seconds.' . PHP_EOL, Console::FG_YELLOW);
        }

        foreach ($result['failed'] as $organisation => $message) {
            $this->stderr((is_string($organisation) ? "$organisation: " : '') . $message . PHP_EOL, Console::FG_RED);
        }

        if ($result['failed']) {
            return ExitCode::UNSPECIFIED_ERROR;
        }

        if ($result['sent']) {
            $this->stdout('Sent subscription payment #' . $payment->id . ' to ' . $result['sent'] . ' Xero ' . ($result['sent'] === 1 ? 'organisation' : 'organisations') . '.' . PHP_EOL, Console::FG_GREEN);
        } elseif (!$result['retryAfter']) {
            $this->stdout('Nothing was sent for subscription payment #' . $payment->id . '. It was already sent, or no organisation is taking it. Its Xero panel shows each organisation’s status.' . PHP_EOL, Console::FG_YELLOW);
        }

        return ExitCode::OK;
    }

    /**
     * Finds paid subscription payments that haven’t been sent to Xero yet, including sends that stalled or failed, and queues them to send.
     */
    public function actionReconcile(): int
    {
        $service = Xero::$plugin->getSubscriptionPayments();

        if (!$service->getSendingOrganisations()) {
            $this->stdout('No organisations are sending subscription payments to Xero.' . PHP_EOL, Console::FG_YELLOW);

            return ExitCode::OK;
        }

        $since = null;

        if ($this->since) {
            $since = DateTimeHelper::toDateTime($this->since, true);

            if (!$since) {
                $this->stderr('Unable to read the --since date “' . $this->since . '”. Use a date such as 2026-12-01.' . PHP_EOL, Console::FG_RED);

                return ExitCode::UNSPECIFIED_ERROR;
            }
        }

        if ($this->subscriptionId) {
            $subscription = Subscription::find()->id($this->subscriptionId)->status(null)->one();

            if (!$subscription) {
                $this->stderr('Unable to find subscription #' . $this->subscriptionId . '.' . PHP_EOL, Console::FG_RED);

                return ExitCode::UNSPECIFIED_ERROR;
            }

            $queued = $service->reconcileSubscription($subscription, $since, $this->refresh);
        } else {
            $errors = [];
            $queued = $service->reconcile($since, $this->refresh, $errors);
        }

        $this->stdout('Queued ' . $queued . ' subscription ' . ($queued === 1 ? 'payment' : 'payments') . ' to send to Xero.' . PHP_EOL, Console::FG_GREEN);

        if (!empty($errors)) {
            foreach ($errors as $subscriptionId => $message) {
                $this->stderr('Unable to check subscription #' . $subscriptionId . ': ' . $message . PHP_EOL, Console::FG_RED);
            }

            return ExitCode::UNSPECIFIED_ERROR;
        }

        return ExitCode::OK;
    }
}
