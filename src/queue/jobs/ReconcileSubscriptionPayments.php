<?php
namespace verbb\xero\queue\jobs;

use verbb\xero\Xero;

use Craft;
use craft\helpers\DateTimeHelper;
use craft\queue\BaseJob;

use craft\commerce\elements\Subscription;

class ReconcileSubscriptionPayments extends BaseJob
{
    // Properties
    // =========================================================================

    public ?int $subscriptionId = null;
    public ?string $since = null;
    public bool $refresh = false;


    // Public Methods
    // =========================================================================

    public function getDescription(): ?string
    {
        // Craft also asks for this just before running the job, where an error would stop the rest of the queue. Xero’s
        // translations aren’t available while it’s disabled.
        return Xero::$plugin ? Craft::t('commerce-xero', 'Check for subscription payments missing from Xero') : 'Check for subscription payments missing from Xero';
    }

    public function execute($queue): void
    {
        $this->setProgress($queue, 0);

        $service = Xero::$plugin->getSubscriptionPayments();
        $since = $this->since ? DateTimeHelper::toDateTime($this->since) ?: null : null;

        if ($this->subscriptionId) {
            $subscription = Subscription::find()->id($this->subscriptionId)->status(null)->one();

            if ($subscription) {
                $service->reconcileSubscription($subscription, $since, $this->refresh);
            }
        } else {
            $service->reconcile($since, $this->refresh);
        }

        $this->setProgress($queue, 1);
    }
}
