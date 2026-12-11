<?php
namespace verbb\xero;

use verbb\xero\base\PluginTrait;
use verbb\xero\models\Settings;
use verbb\xero\queue\jobs\SendToXero;
use verbb\xero\variables\XeroVariable;
use verbb\xero\web\assets\cp\XeroAsset;

use Craft;
use craft\base\Plugin;
use craft\events\RegisterUrlRulesEvent;
use craft\helpers\UrlHelper;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use craft\web\View;

use yii\base\Event;

use Throwable;

use craft\commerce\elements\Order;
use craft\commerce\elements\Subscription;
use craft\commerce\services\Subscriptions;

class Xero extends Plugin
{
    // Properties
    // =========================================================================

    public bool $hasCpSection = true;
    public bool $hasCpSettings = true;
    public string $schemaVersion = '1.4.0';


    // Traits
    // =========================================================================

    use PluginTrait;


    // Public Methods
    // =========================================================================

    public function init(): void
    {
        parent::init();

        self::$plugin = $this;

        $this->_registerVariables();
        $this->_registerCraftEventListeners();

        if (Craft::$app->getRequest()->getIsCpRequest()) {
            $this->_registerCpRoutes();
            $this->_registerTemplateHooks();
        }

        if (Craft::$app->getRequest()->getIsSiteRequest()) {
            $this->_registerSiteRoutes();
        }
    }

    public function getPluginName(): string
    {
        return Craft::t('commerce-xero', $this->getSettings()->pluginName);
    }

    public function getCpNavItem(): array
    {
        $nav = parent::getCpNavItem();

        $nav['label'] = $this->getPluginName();
        $nav['url'] = 'xero';

        if (Craft::$app->getUser()->checkPermission('accessPlugin-commerce-xero')) {
            $nav['subnav']['organisations'] = [
                'label' => Craft::t('commerce-xero', 'Organisations'),
                'url' => 'xero/organisations',
            ];
        }

        if (Craft::$app->getUser()->getIsAdmin() && Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            $nav['subnav']['settings'] = [
                'label' => Craft::t('commerce-xero', 'Settings'),
                'url' => 'xero/settings',
            ];
        }

        return $nav;
    }

    public function getSettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('xero/settings'));
    }


    // Protected Methods
    // =========================================================================

    protected function createSettingsModel(): Settings
    {
        return new Settings();
    }


    // Private Methods
    // =========================================================================

    private function _registerCpRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, function(RegisterUrlRulesEvent $event) {
            $event->rules['xero'] = ['template' => 'commerce-xero/index'];
            $event->rules['xero/organisations'] = 'commerce-xero/organisations/index';
            $event->rules['xero/organisations/new'] = 'commerce-xero/organisations/edit';
            $event->rules['xero/organisations/<id:\d+>'] = 'commerce-xero/organisations/edit';
            $event->rules['xero/settings'] = 'commerce-xero/plugin/settings';

            if (Craft::$app->getConfig()->getGeneral()->headlessMode || !Craft::$app->getConfig()->getGeneral()->cpTrigger) {
                $event->rules['xero/auth/callback'] = 'commerce-xero/auth/callback';
            }
        });
    }

    private function _registerSiteRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_SITE_URL_RULES, function(RegisterUrlRulesEvent $event) {
            $event->rules['xero/auth/callback'] = 'commerce-xero/auth/callback';
        });
    }

    private function _registerVariables(): void
    {
        Event::on(CraftVariable::class, CraftVariable::EVENT_INIT, function(Event $event) {
            $event->sender->set('xero', XeroVariable::class);
        });
    }

    private function _registerTemplateHooks(): void
    {
        // Show each payment's Xero status on the subscription's page
        Craft::$app->getView()->hook('cp.commerce.subscriptions.edit.content', function(array &$context) {
            $subscription = $context['subscription'] ?? null;
            $user = Craft::$app->getUser();

            if (!$subscription instanceof Subscription || !$user->checkPermission('accessPlugin-commerce-xero') || !$user->checkPermission('commerce-manageSubscriptions')) {
                return '';
            }

            // A problem with this pane shouldn't stop Commerce's subscription page from loading.
            try {
                return Craft::$app->getView()->renderTemplate('commerce-xero/subscriptions/_pane', [
                    'subscription' => $subscription,
                    'payments' => $this->getSubscriptionPayments()->getPaymentsBySubscriptionId($subscription->id),
                    'organisations' => $this->getSubscriptionPayments()->getSendingOrganisations(),
                ]);
            } catch (Throwable $e) {
                self::error('Unable to show Xero subscription payments: “{message}” {file}:{line}', [
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);

                return '';
            }
        });
    }

    private function _registerCraftEventListeners(): void
    {
        // Send completed and paid orders off to Xero (30 second delay)
        Event::on(Order::class, Order::EVENT_AFTER_ORDER_PAID, function(Event $event) {
            /** @var Order $order */
            $order = $event->sender;

            if (!self::$plugin->getService()->isOrderEligible($order)) {
                return;
            }

            Craft::$app->getQueue()->delay(30)->push(new SendToXero([
                'orderId' => $order->id,
            ]));
        });

        // Send paid subscription charges to Xero, and check new subscriptions for any payment the gateway missed
        Event::on(Subscriptions::class, Subscriptions::EVENT_RECEIVE_SUBSCRIPTION_PAYMENT, [$this->getSubscriptionPayments(), 'handleReceivePayment']);
        Event::on(Subscriptions::class, Subscriptions::EVENT_AFTER_CREATE_SUBSCRIPTION, [$this->getSubscriptionPayments(), 'handleCreateSubscription']);

        // Commerce never reports subscription refunds, so listen for them on the Stripe gateway's webhooks. The class
        // is named as a string, as the Stripe gateway is optional, and the handler never runs without it.
        Event::on('craft\\commerce\\stripe\\base\\Gateway', 'receiveWebhook', [$this->getSubscriptionPayments(), 'handleStripeWebhook']);

        Event::on(View::class, View::EVENT_END_BODY, function($event) {
            $request = Craft::$app->getRequest();
            $user = Craft::$app->getUser();

            // Check if on the order overview screen, or editing an order
            if ($request->isCpRequest &&
                $user->checkPermission('accessPlugin-commerce-xero') &&
                $user->checkPermission('commerce-manageOrders') &&
                str_contains($request->fullPath, '/commerce/orders')
            ) {
                $event->sender->registerAssetBundle(XeroAsset::class);

                $routeParams = Craft::$app->getUrlManager()->getRouteParams();
                $orderId = $routeParams['orderId'] ?? '';

                if ($orderId) {
                    $order = Order::find()->id($orderId)->one();

                    if ($order && self::$plugin->getService()->isOrderEligible($order)) {
                        $event->sender->registerJs("(function() {
                            new Craft.Xero.CpSendOrderToXero('" . $order->id . "');
                        })();");
                    }
                }
            }
        });
    }
}
