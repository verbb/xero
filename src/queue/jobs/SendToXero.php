<?php
namespace verbb\xero\queue\jobs;

use verbb\xero\Xero;

use Craft;
use craft\queue\BaseJob;

use Exception;

class SendToXero extends BaseJob
{
    // Properties
    // =========================================================================

    public int $orderId;


    // Public Methods
    // =========================================================================

    public function getDescription(): ?string
    {
        // Craft also asks for this just before running the job, where an error would stop the rest of the queue. Xero’s
        // translations aren’t available while it’s disabled.
        return Xero::$plugin ? Craft::t('commerce-xero', 'Send Order to Xero') : 'Send Order to Xero';
    }

    public function execute($queue): void
    {
        $this->setProgress($queue, 0);

        $service = Xero::$plugin->getService();
        $order = $service->getEligibleOrderById($this->orderId);
        $error = null;

        if ($order) {
            $service->sendOrder($order, $error);
        }

        // Fail the job so the queue shows it, and the order can be sent again by retrying it.
        if ($error !== null) {
            throw new Exception(Craft::t('commerce-xero', 'Couldn’t send order #{id} to Xero. {error}', [
                'id' => $this->orderId,
                'error' => $error,
            ]));
        }

        $this->setProgress($queue, 1);
    }
}
