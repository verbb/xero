<?php
namespace verbb\xero\queue\jobs;

use verbb\xero\Xero;

use Craft;
use craft\queue\BaseJob;

use Exception;

class SendSubscriptionPaymentToXero extends BaseJob
{
    // Properties
    // =========================================================================

    public int $subscriptionPaymentId;


    // Public Methods
    // =========================================================================

    public function getDescription(): ?string
    {
        // Craft also asks for this just before running the job, where an error would stop the rest of the queue. Xero’s
        // translations aren’t available while it’s disabled.
        return Xero::$plugin ? Craft::t('commerce-xero', 'Send subscription payment to Xero') : 'Send subscription payment to Xero';
    }

    public function execute($queue): void
    {
        $this->setProgress($queue, 0);

        $service = Xero::$plugin->getSubscriptionPayments();
        $payment = $service->getPaymentById($this->subscriptionPaymentId);

        if (!$payment) {
            return;
        }

        $result = $service->sendPayment($payment);

        // Another job is sending this payment, or Xero asked us to slow down, so try again later without failing.
        if ($result['locked'] || $result['retryAfter']) {
            $service->queueSend($payment, $result['retryAfter'] ?? $service::DEFAULT_RETRY_AFTER);
        }

        $this->setProgress($queue, 1);

        // Fail the job so the queue utility shows it. Retrying it only resends what's left for each organisation.
        if ($result['failed']) {
            $errors = [];

            foreach ($result['failed'] as $organisation => $message) {
                $errors[] = is_string($organisation) ? "$organisation: $message" : $message;
            }

            throw new Exception(Craft::t('commerce-xero', 'Couldn’t send subscription payment #{id} to Xero. {errors}', [
                'id' => $payment->id,
                'errors' => implode(' ', $errors),
            ]));
        }
    }
}
