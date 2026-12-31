<?php
namespace verbb\xero\services;

use verbb\xero\Xero;
use verbb\xero\events\OrganisationEvent;
use verbb\xero\models\Organisation;
use verbb\xero\records\Organisation as OrganisationRecord;

use Craft;
use craft\base\MemoizableArray;
use craft\db\Query;
use craft\helpers\App;
use craft\helpers\ArrayHelper;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\Sequence;

use yii\base\Component;

use DateTime;
use DateTimeZone;
use Exception;
use Throwable;

use verbb\auth\Auth;

class Organisations extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_BEFORE_SAVE_ORGANISATION = 'beforeSaveOrganisation';
    public const EVENT_AFTER_SAVE_ORGANISATION = 'afterSaveOrganisation';
    public const EVENT_BEFORE_DELETE_ORGANISATION = 'beforeDeleteOrganisation';
    public const EVENT_AFTER_DELETE_ORGANISATION = 'afterDeleteOrganisation';
    public const CONNECTION_LOCK_TIMEOUT = 10;
    public const ORGANISATIONS_CREATED_SEQUENCE = 'commerce-xero:organisationsCreated';

    // The date the landing page's setup checklist was added. Installs made before it never see the checklist.
    public const SETUP_CHECKLIST_SINCE = '2026-11-23';


    // Properties
    // =========================================================================

    private ?MemoizableArray $_organisations = null;


    // Public Methods
    // =========================================================================

    public function getAllOrganisations(): array
    {
        return $this->_organisations()->all();
    }

    public function getAllEnabledOrganisations(): array
    {
        return $this->_organisations()->where('enabled', true)->all();
    }

    public function getAllConfiguredOrganisations(): array
    {
        $organisations = [];

        foreach ($this->getAllEnabledOrganisations() as $organisation) {
            if ($organisation->isConfigured()) {
                $organisations[] = $organisation;
            }
        }

        return $organisations;
    }

    /**
     * The landing page's setup steps, or null once it should be the organisations list.
     *
     * Only installs made since the checklist was added see it, so sites that update the plugin keep their list. It
     * leaves at the first organisation, counting deleted ones, since organisations aren't kept in a trash.
     */
    public function getSetupSteps(): ?array
    {
        $installDate = Craft::$app->getPlugins()->getStoredPluginInfo('commerce-xero')['installDate'] ?? null;

        if (!$installDate || $installDate < new DateTime(self::SETUP_CHECKLIST_SINCE, new DateTimeZone('UTC'))) {
            return null;
        }

        if ($this->getAllOrganisations() || (int)Sequence::current(self::ORGANISATIONS_CREATED_SEQUENCE) > 0) {
            return null;
        }

        $settings = Xero::$plugin->getSettings();

        return [
            // Resolve environment variables, as connecting does, so an unset variable doesn't count.
            'credentials' => App::parseEnv($settings->clientId) && App::parseEnv($settings->clientSecret),
        ];
    }

    public function getAllOrganisationsByParams(array $params): array
    {
        $limit = ArrayHelper::remove($params, 'limit');

        $query = $this->_createOrganisationQuery()->where($params)->limit($limit)->all();

        return array_map(function($result) {
            return new Organisation($result);
        }, $query);
    }

    public function getOrganisationById(int $id, bool $enabledOnly = false, bool $connectedOnly = false): ?Organisation
    {
        $organisation = $this->_organisations()->firstWhere('id', $id);

        if ($organisation && (($enabledOnly && !$organisation->enabled) || ($connectedOnly && !$organisation->isConnected()))) {
            return null;
        }

        return $organisation;
    }

    public function getOrganisationByParams(array $params): ?Organisation
    {
        $params['limit'] = 1;

        return $this->getAllOrganisationsByParams($params)[0] ?? null;
    }

    public function saveOrganisation(Organisation $organisation, bool $runValidation = true): bool
    {
        $isNewOrganisation = !$organisation->id;

        // Fire a 'beforeSaveOrganisation' event
        if ($this->hasEventHandlers(self::EVENT_BEFORE_SAVE_ORGANISATION)) {
            $this->trigger(self::EVENT_BEFORE_SAVE_ORGANISATION, new OrganisationEvent([
                'organisation' => $organisation,
                'isNew' => $isNewOrganisation,
            ]));
        }

        if (!$organisation->beforeSave($isNewOrganisation)) {
            return false;
        }

        if ($runValidation && !$organisation->validate()) {
            Craft::info('Organisation not saved due to validation error.', __METHOD__);

            return false;
        }

        $organisationRecord = $this->_getOrganisationRecordById($organisation->id);

        // Subscription payments are only sent from the time sending is turned on, so turning it on doesn't send history.
        if (!$organisation->sendSubscriptionPayments) {
            $organisation->subscriptionsEnabledDate = null;
        } elseif (!$organisationRecord->sendSubscriptionPayments || !$organisation->subscriptionsEnabledDate) {
            $organisation->subscriptionsEnabledDate = new DateTime();
        }

        $organisationRecord->enabled = $organisation->enabled;
        $organisationRecord->createPayments = $organisation->createPayments;
        $organisationRecord->updateInventory = $organisation->updateInventory;
        $organisationRecord->accountSales = $organisation->accountSales;
        $organisationRecord->accountReceivable = $organisation->accountReceivable;
        $organisationRecord->accountShipping = $organisation->accountShipping;
        $organisationRecord->accountRounding = $organisation->accountRounding;
        $organisationRecord->accountDiscounts = $organisation->accountDiscounts;
        $organisationRecord->accountAdditionalFees = $organisation->accountAdditionalFees;
        $organisationRecord->accountLineItemTax = $organisation->accountLineItemTax;
        $organisationRecord->accountInvoiceStatus = $organisation->accountInvoiceStatus;
        $organisationRecord->taxTypeMapping = Json::encode($organisation->taxTypeMapping);
        $organisationRecord->untaxedTaxType = $organisation->untaxedTaxType;
        $organisationRecord->sendSubscriptionPayments = (bool)$organisation->sendSubscriptionPayments;
        $organisationRecord->subscriptionsEnabledDate = Db::prepareDateForDb($organisation->subscriptionsEnabledDate);
        $organisationRecord->accountSubscriptions = $organisation->accountSubscriptions;
        $organisationRecord->subscriptionLineItemTax = $organisation->subscriptionLineItemTax;
        $organisationRecord->subscriptionTaxType = $organisation->subscriptionTaxType;
        $organisationRecord->subscriptionPlanAccounts = Json::encode($organisation->subscriptionPlanAccounts);

        if ($isNewOrganisation) {
            $maxSortOrder = (new Query())
                ->from(['{{%xero_organisations}}'])
                ->max('[[sortOrder]]');

            $organisationRecord->sortOrder = $maxSortOrder ? $maxSortOrder + 1 : 1;
        }

        $organisationRecord->save(false);

        if (!$organisation->id) {
            $organisation->id = $organisationRecord->id;
        }

        if ($isNewOrganisation) {
            $this->_recordOrganisationCreated();
        }

        $organisation->afterSave($isNewOrganisation);

        // Fire an 'afterSaveOrganisation' event
        if ($this->hasEventHandlers(self::EVENT_AFTER_SAVE_ORGANISATION)) {
            $this->trigger(self::EVENT_AFTER_SAVE_ORGANISATION, new OrganisationEvent([
                'organisation' => $organisation,
                'isNew' => $isNewOrganisation,
            ]));
        }

        return true;
    }

    public function reorderOrganisations(array $organisationIds): bool
    {
        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            foreach ($organisationIds as $organisationOrder => $organisationId) {
                $organisationRecord = $this->_getOrganisationRecordById($organisationId);
                $organisationRecord->sortOrder = $organisationOrder + 1;
                $organisationRecord->save();
            }

            $transaction->commit();
        } catch (Throwable $e) {
            $transaction->rollBack();

            throw $e;
        }

        return true;
    }

    public function deleteOrganisationById(int $organisationId): bool
    {
        $organisation = $this->getOrganisationById($organisationId);

        if (!$organisation) {
            return false;
        }

        return $this->deleteOrganisation($organisation);
    }

    public function deleteOrganisation(Organisation $organisation): bool
    {
        if (!$organisation->id) {
            $organisation->addError('id', Craft::t('commerce-xero', 'Couldn’t delete organisation.'));

            return false;
        }

        $mutex = Craft::$app->getMutex();
        $lockName = $this->getConnectionLockName($organisation->id);

        if (!$mutex->acquire($lockName, self::CONNECTION_LOCK_TIMEOUT)) {
            $organisation->addError('id', Craft::t('commerce-xero', 'This organisation is already being updated. Please try again.'));

            return false;
        }

        try {
            return $this->_deleteOrganisation($organisation);
        } finally {
            $mutex->release($lockName);
        }
    }

    public function getConnectionLockName(int $organisationId): string
    {
        return sprintf('commerce-xero:connection:%d', $organisationId);
    }


    // Private Methods
    // =========================================================================

    private function _deleteOrganisation(Organisation $organisation): bool
    {
        // Fire a 'beforeDeleteOrganisation' event
        if ($this->hasEventHandlers(self::EVENT_BEFORE_DELETE_ORGANISATION)) {
            $this->trigger(self::EVENT_BEFORE_DELETE_ORGANISATION, new OrganisationEvent([
                'organisation' => $organisation,
            ]));
        }

        // Keep retry credentials and the local organisation until Xero confirms revocation.
        if (!$organisation->revokeConnection()) {
            $organisation->addError('id', Craft::t('commerce-xero', 'Couldn’t disconnect this organisation from Xero. Please try again.'));

            return false;
        }

        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            Auth::getInstance()->getTokens()->deleteTokenByOwnerReference('commerce-xero', (string)$organisation->id);

            $deleted = Craft::$app->getDb()->createCommand()
                ->delete('{{%xero_organisations}}', ['id' => $organisation->id])
                ->execute();

            if (!$deleted) {
                $transaction->rollBack();
                $organisation->addError('id', Craft::t('commerce-xero', 'Couldn’t delete organisation.'));

                return false;
            }

            $transaction->commit();
        } catch (Throwable $e) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }

            throw $e;
        }

        // Fire an 'afterDeleteOrganisation' event
        if ($this->hasEventHandlers(self::EVENT_AFTER_DELETE_ORGANISATION)) {
            $this->trigger(self::EVENT_AFTER_DELETE_ORGANISATION, new OrganisationEvent([
                'organisation' => $organisation,
            ]));
        }

        // Clear caches
        $this->_organisations = null;

        return true;
    }

    private function _recordOrganisationCreated(): void
    {
        try {
            Sequence::next(self::ORGANISATIONS_CREATED_SEQUENCE);
        } catch (Throwable $e) {
            // The organisation is saved, so a busy lock shouldn't fail the save.
            Xero::error('Unable to record a new organisation: “{message}”.', [
                'message' => $e->getMessage(),
            ]);
        }
    }

    private function _organisations(): MemoizableArray
    {
        if (!isset($this->_organisations)) {
            $this->_organisations = new MemoizableArray(
                $this->_createOrganisationQuery()->all(),
                fn(array $result) => new Organisation($result),
            );
        }

        return $this->_organisations;
    }

    private function _createOrganisationQuery(): Query
    {
        return (new Query())
            ->select([
                'id',
                'enabled',
                'createPayments',
                'updateInventory',
                'accountSales',
                'accountReceivable',
                'accountShipping',
                'accountRounding',
                'accountDiscounts',
                'accountAdditionalFees',
                'accountLineItemTax',
                'accountInvoiceStatus',
                'taxTypeMapping',
                'untaxedTaxType',
                'sendSubscriptionPayments',
                'subscriptionsEnabledDate',
                'accountSubscriptions',
                'subscriptionLineItemTax',
                'subscriptionTaxType',
                'subscriptionPlanAccounts',
                'sortOrder',
                'dateCreated',
                'dateUpdated',
                'uid',
            ])
            ->from(['{{%xero_organisations}}'])
            ->orderBy(['sortOrder' => SORT_ASC]);
    }

    private function _getOrganisationRecordById(?int $organisationId = null): ?OrganisationRecord
    {
        if ($organisationId !== null) {
            $organisationRecord = OrganisationRecord::findOne(['id' => $organisationId]);

            if (!$organisationRecord) {
                throw new Exception(Craft::t('commerce-xero', 'No organisation exists with the ID “{id}”.', ['id' => $organisationId]));
            }
        } else {
            $organisationRecord = new OrganisationRecord();
        }

        return $organisationRecord;
    }

}
