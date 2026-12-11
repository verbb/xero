<?php
namespace verbb\xero\controllers;

use verbb\xero\Xero;
use verbb\xero\queue\jobs\ReconcileSubscriptionPayments;

use Craft;
use craft\web\Controller;

use yii\web\BadRequestHttpException;
use yii\web\Response;

use craft\commerce\elements\Subscription;

class SubscriptionsController extends Controller
{
    // Public Methods
    // =========================================================================

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireCpRequest();
        $this->requirePermission('accessPlugin-commerce-xero');
        $this->requirePermission('commerce-manageSubscriptions');

        return true;
    }

    public function actionSend(): Response
    {
        $this->requirePostRequest();

        $service = Xero::$plugin->getSubscriptionPayments();
        $paymentId = filter_var($this->request->getRequiredBodyParam('paymentId'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        $payment = $paymentId ? $service->getPaymentById($paymentId) : null;

        if (!$payment || !$payment->getSubscription()) {
            throw new BadRequestHttpException(Craft::t('commerce-xero', 'The subscription payment can’t be sent to Xero.'));
        }

        // Sending by hand includes every organisation sending subscription payments, whenever it turned sending on.
        $service->addAllOrganisations($payment);
        $service->queueSend($payment);

        return $this->asSuccess(Craft::t('commerce-xero', 'Subscription payment queued to send to Xero.'));
    }

    public function actionReconcile(): Response
    {
        $this->requirePostRequest();

        $subscriptionId = filter_var($this->request->getRequiredBodyParam('subscriptionId'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        $subscription = $subscriptionId ? Subscription::find()->id($subscriptionId)->status(null)->one() : null;

        if (!$subscription) {
            throw new BadRequestHttpException(Craft::t('commerce-xero', 'Unable to find the subscription.'));
        }

        Craft::$app->getQueue()->push(new ReconcileSubscriptionPayments([
            'subscriptionId' => $subscription->id,
            'refresh' => true,
        ]));

        return $this->asSuccess(Craft::t('commerce-xero', 'Checking for payments missing from Xero.'));
    }
}
