<?php
namespace verbb\xero\controllers;

use verbb\xero\Xero;
use verbb\xero\models\Organisation;
use verbb\xero\models\Settings;

use Craft;
use craft\helpers\ArrayHelper;
use craft\helpers\Json;
use craft\web\Controller;

use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class OrganisationsController extends Controller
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

        return true;
    }

    public function actionIndex(): Response
    {
        /* @var Settings $settings */
        $settings = Xero::$plugin->getSettings();

        $organisations = Xero::$plugin->getOrganisations()->getAllOrganisations();

        return $this->renderTemplate('commerce-xero/organisations', [
            'organisations' => $organisations,
            'settings' => $settings,
            'setup' => Xero::$plugin->getOrganisations()->getSetupSteps(),
        ]);
    }

    public function actionEdit(?int $id = null, ?Organisation $organisation = null): Response
    {
        $organisationsService = Xero::$plugin->getOrganisations();

        if ($organisation === null) {
            if ($id !== null) {
                $organisation = $organisationsService->getOrganisationById($id);

                if ($organisation === null) {
                    throw new NotFoundHttpException('Organisation not found');
                }
            } else {
                $organisation = new Organisation();
            }
        }

        if ($id && $organisationsService->getOrganisationById($id)) {
            $title = $organisation->getName() ?? Craft::t('commerce-xero', 'Edit Organisation');
        } else {
            $title = Craft::t('commerce-xero', 'Create a new organisation');
        }

        return $this->renderTemplate('commerce-xero/organisations/_edit', [
            'title' => $title,
            'organisation' => $organisation,
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();

        $organisationsService = Xero::$plugin->getOrganisations();
        $organisationId = $this->request->getParam('organisationId') ?: null;
        $oldOrganisation = null;

        if ($organisationId) {
            $oldOrganisation = $organisationsService->getOrganisationById($organisationId);

            if (!$oldOrganisation) {
                throw new BadRequestHttpException("Invalid organisation ID: $organisationId");
            }
        }

        // The account and subscription fields are only shown for a connected organisation, so keep the saved value of
        // any field that wasn't posted, such as when a disconnected organisation is saved.
        $param = function(string $name) use ($oldOrganisation): mixed {
            $value = $this->request->getBodyParam($name);

            return $value === null && $oldOrganisation ? $oldOrganisation->$name : $value;
        };

        $planAccounts = $param('subscriptionPlanAccounts') ?: [];

        // Archived plans without a saved account aren't listed, so keep the accounts of any plan that wasn't posted.
        if ($oldOrganisation && is_array($planAccounts)) {
            foreach ($oldOrganisation->subscriptionPlanAccounts as $planId => $account) {
                if (!array_key_exists($planId, $planAccounts)) {
                    $planAccounts[$planId] = $account;
                }
            }
        }

        $organisation = new Organisation([
            'id' => $organisationId,
            'enabled' => (bool)$this->request->getParam('enabled'),
            'createPayments' => (bool)$param('createPayments'),
            'updateInventory' => (bool)$param('updateInventory'),
            'accountSales' => $param('accountSales'),
            'accountReceivable' => $param('accountReceivable'),
            'accountShipping' => $param('accountShipping'),
            'accountRounding' => $param('accountRounding'),
            'accountDiscounts' => $param('accountDiscounts'),
            'accountAdditionalFees' => $param('accountAdditionalFees'),
            'accountLineItemTax' => $param('accountLineItemTax'),
            'accountInvoiceStatus' => $param('accountInvoiceStatus'),
            'taxTypeMapping' => $param('taxTypeMapping') ?: [],
            'untaxedTaxType' => $param('untaxedTaxType') ?: null,
            'sendSubscriptionPayments' => (bool)$param('sendSubscriptionPayments'),
            'subscriptionsEnabledDate' => $oldOrganisation?->subscriptionsEnabledDate,
            'accountSubscriptions' => $param('accountSubscriptions') ?: null,
            'subscriptionLineItemTax' => $param('subscriptionLineItemTax') ?: 'Inclusive',
            'subscriptionTaxType' => $param('subscriptionTaxType') ?: null,
            'subscriptionPlanAccounts' => $planAccounts,
        ]);

        if (!$organisationsService->saveOrganisation($organisation)) {
            return $this->asModelFailure($organisation, Craft::t('commerce-xero', 'Couldn’t save organisation.'), 'organisation');
        }

        return $this->asModelSuccess($organisation, Craft::t('commerce-xero', 'Organisation saved.'), 'organisation');
    }

    public function actionReorder(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $organisationIds = Json::decode($this->request->getRequiredBodyParam('ids'));
        Xero::$plugin->getOrganisations()->reorderOrganisations($organisationIds);

        return $this->asSuccess();
    }

    public function actionDelete(): ?Response
    {
        $this->requirePostRequest();

        // The index table posts `id` as JSON, and the edit page submits its form's `organisationId`.
        $organisationId = $this->request->getBodyParam('id') ?? $this->request->getRequiredBodyParam('organisationId');

        if (!Xero::$plugin->getOrganisations()->deleteOrganisationById($organisationId)) {
            return $this->asFailure(Craft::t('commerce-xero', 'Couldn’t delete organisation.'));
        }

        return $this->asSuccess(Craft::t('commerce-xero', 'Organisation deleted.'));
    }

    public function actionRefreshSettings(): Response
    {
        $this->requireAcceptsJson();

        $organisationsService = Xero::$plugin->getOrganisations();

        $organisationHandle = $this->request->getRequiredBodyParam('organisation');
        $setting = $this->request->getRequiredBodyParam('setting');

        $organisation = $organisationsService->getOrganisationByHandle($organisationHandle);

        if (!$organisation) {
            throw new BadRequestHttpException("Invalid organisation: $organisationHandle");
        }

        return $this->asJson($organisation->getOrganisationSettings($setting, false));
    }
}
