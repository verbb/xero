<?php
namespace verbb\xero\models;

use verbb\xero\Xero;

use Craft;
use craft\base\SavableComponent;
use craft\base\SavableComponentInterface;
use craft\helpers\App;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;

use DateTime;
use RuntimeException;
use Throwable;

use craft\commerce\Plugin as Commerce;

use GuzzleHttp\Exception\RequestException;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Token\AccessTokenInterface;

use verbb\auth\Auth;
use verbb\auth\base\OAuthProviderInterface;
use verbb\auth\base\OAuthProviderTrait;
use verbb\auth\clients\xero\provider\XeroResourceOwner;
use verbb\auth\clients\xero\provider\XeroTenant;
use verbb\auth\models\Token;
use verbb\auth\providers\Xero as XeroProvider;

class Organisation extends SavableComponent implements OAuthProviderInterface, SavableComponentInterface
{
    // Static Methods
    // =========================================================================

    public static function getOAuthProviderClass(): string
    {
        return XeroProvider::class;
    }


    // Traits
    // =========================================================================

    use OAuthProviderTrait;


    // Properties
    // =========================================================================

    public ?bool $enabled = null;
    public ?bool $createPayments = null;
    public ?bool $updateInventory = null;
    public ?string $accountSales = null;
    public ?string $accountReceivable = null;
    public ?string $accountShipping = null;
    public ?string $accountRounding = null;
    public ?string $accountDiscounts = null;
    public ?string $accountAdditionalFees = null;
    public ?string $accountLineItemTax = 'Inclusive';
    public ?string $accountInvoiceStatus = 'AUTHORISED';
    public ?string $untaxedTaxType = null;
    public ?bool $sendSubscriptionPayments = null;
    public ?DateTime $subscriptionsEnabledDate = null;
    public ?string $accountSubscriptions = null;
    public ?string $subscriptionLineItemTax = 'Inclusive';
    public ?string $subscriptionTaxType = null;
    public ?int $sortOrder = null;
    public ?string $uid = null;

    private array $_accounts = [];
    private ?array $_taxRates = null;
    private array $_taxTypeMapping = [];
    private array $_subscriptionPlanAccounts = [];
    private ?Tenant $_tenant = null;
    private ?Profile $_profile = null;


    // Public Methods
    // =========================================================================

    public function defineRules(): array
    {
        $rules = parent::defineRules();

        $rules[] = [['accountSales', 'accountReceivable', 'accountShipping', 'accountRounding'], 'required', 'when' => fn() => $this->enabled && $this->isConnected()];
        $rules[] = [['accountSubscriptions'], 'required', 'when' => fn() => $this->enabled && $this->sendSubscriptionPayments && $this->isConnected()];
        $rules[] = [['subscriptionLineItemTax'], 'in', 'range' => ['Inclusive', 'Exclusive', 'NoTax']];
        $rules[] = [['id'], 'number', 'integerOnly' => true];

        return $rules;
    }

    public function getClientId(): ?string
    {
        return App::parseEnv(Xero::$plugin->getSettings()->clientId);
    }

    public function getClientSecret(): ?string
    {
        return App::parseEnv(Xero::$plugin->getSettings()->clientSecret);
    }

    public function getRedirectUri(): ?string
    {
        return Xero::$plugin->getSettings()->getRedirectUri();
    }

    public function isConfigured(): bool
    {
        return $this->getClientId() && $this->getClientSecret();
    }

    public function isConnected(): bool
    {
        return (bool)$this->getToken();
    }

    public function getCpEditUrl(): string
    {
        return UrlHelper::cpUrl("xero/organisations/$this->id");
    }

    public function getToken(): ?Token
    {
        if ($this->id) {
            return Auth::getInstance()->getTokens()->getTokenByOwnerReference('commerce-xero', (string)$this->id);
        }

        return null;
    }

    public function tenantRequest(string $method = 'GET', string $uri = '', array $options = [])
    {
        $options['headers']['Xero-Tenant-Id'] = $this->getTenantId();

        return $this->request($method, $uri, $options);
    }

    public function disconnect(): void
    {
        $this->revokeConnection();
    }

    public function revokeConnection(): bool
    {
        if (!$this->id) {
            return true;
        }

        $tokens = Auth::getInstance()->getTokens()->getAllTokensByOwnerReference('commerce-xero', (string)$this->id);
        $connectionTokens = [];

        foreach ($tokens as $token) {
            $tenant = new Tenant($token->getToken()?->getValues()['tenant'] ?? []);

            if (!$tenant->id) {
                $this->_logApiError(new RuntimeException('Unable to disconnect Xero without a stored connection ID.'));

                return false;
            }

            // Auth tolerates duplicate rows, so retain one credential for every distinct Xero connection.
            $connectionTokens[$tenant->id] ??= $token;
        }

        foreach ($connectionTokens as $connectionId => $token) {
            if (!$this->_revokeConnection($token, $connectionId)) {
                return false;
            }
        }

        return true;
    }


    public function getTenant(): ?Tenant
    {
        if ($this->_tenant) {
            return $this->_tenant;
        }

        $token = $this->getToken()?->getToken() ?? null;

        if ($token) {
            $tenantData = $token->getValues()['tenant'] ?? [];

            $this->_tenant = new Tenant($tenantData);
        }

        return $this->_tenant;
    }

    public function getTenantId(): ?string
    {
        return $this->getTenant()?->tenantId ?? null;
    }

    public function getName(): ?string
    {
        return $this->getTenant()?->tenantName ?? Craft::t('commerce-xero', 'Tenant');
    }

    public function getProfile(): ?Profile
    {
        if ($this->_profile) {
            return $this->_profile;
        }

        try {
            $token = $this->getToken()?->getToken() ?? null;

            if ($token) {
                $resourceData = $this->getOAuthProvider()->getResourceOwner($token) ?? [];

                $this->_profile = new Profile($resourceData);
            }
        } catch (Throwable $e) {
            $messageText = $e->getMessage();

            // Check for Guzzle errors, which are truncated in the exception `getMessage()`.
            if ($e instanceof RequestException && $e->getResponse()) {
                $messageText = (string)$e->getResponse()->getBody()->getContents();
            }

            Xero::error(Craft::t('commerce-xero', 'API error: “{message}” {file}:{line}', [
                'message' => $messageText,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]));
        }

        return $this->_profile;
    }

    public function getAccounts(): array
    {
        if ($this->_accounts) {
            return $this->_accounts;
        }

        try {
            $response = $this->tenantRequest('GET', 'api.xro/2.0/Accounts');

            $accounts = $response['Accounts'] ?? [];
            $this->_accounts = [];

            foreach ($accounts as $account) {
                $this->_accounts[] = new Account([
                    'id' => $account['AccountID'],
                    'code' => $account['Code'] ?? null,
                    'name' => $account['Name'] ?? null,
                    'status' => $account['Status'] ?? null,
                    'type' => $account['Type'] ?? null,
                ]);
            }
        } catch (Throwable $e) {
            $messageText = $e->getMessage();

            // Check for Guzzle errors, which are truncated in the exception `getMessage()`.
            if ($e instanceof RequestException && $e->getResponse()) {
                $messageText = (string)$e->getResponse()->getBody()->getContents();
            }

            Xero::error(Craft::t('commerce-xero', 'API error: “{message}” {file}:{line}', [
                'message' => $messageText,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]));
        }

        return $this->_accounts;
    }

    public function getAccountOptions(): array
    {
        $placeholder = [
            ['label' => Craft::t('commerce-xero', 'Select an option'), 'value' => ''],
        ];

        $options = [];

        foreach ($this->getAccounts() as $account) {
            $label = "$account->name - $account->code - $account->type";

            $options[] = ['label' => $label, 'value' => $account->code];
        }

        // Sort the options array alphabetically by the 'label' key
        usort($options, fn($a, $b) => strcmp($a['label'], $b['label']));

        return array_merge($placeholder, $options);
    }

    public function getAccountByCode(string $code): ?Account
    {
        foreach ($this->getAccounts() as $account) {
            if ($account->code === $code) {
                return $account;
            }
        }

        return null;
    }

    public function getTaxTypeMapping(): array
    {
        return $this->_taxTypeMapping;
    }

    public function setTaxTypeMapping(array|string|null $value): void
    {
        if (is_string($value)) {
            $value = Json::decodeIfJson($value);
        }

        $this->_taxTypeMapping = [];

        foreach ((array)$value as $taxRateId => $taxType) {
            // Editable table rows post each Xero tax type inside its own column.
            if (is_array($taxType)) {
                $taxType = $taxType['taxType'] ?? null;
            }

            if (is_string($taxType) && $taxType !== '') {
                $this->_taxTypeMapping[(string)$taxRateId] = $taxType;
            }
        }
    }

    public function hasTaxTypeMapping(): bool
    {
        return $this->_taxTypeMapping || $this->untaxedTaxType;
    }

    public function getMappedTaxType(int|string|null $taxRateId): ?string
    {
        if ($taxRateId === null) {
            return null;
        }

        return $this->_taxTypeMapping[(string)$taxRateId] ?? null;
    }

    public function isSendingSubscriptionPayments(): bool
    {
        return $this->enabled && $this->sendSubscriptionPayments;
    }

    public function getSubscriptionPlanAccounts(): array
    {
        return $this->_subscriptionPlanAccounts;
    }

    public function setSubscriptionPlanAccounts(array|string|null $value): void
    {
        if (is_string($value)) {
            $value = Json::decodeIfJson($value);
        }

        $this->_subscriptionPlanAccounts = [];

        foreach ((array)$value as $planId => $account) {
            // Editable table rows post each account code inside its own column.
            if (is_array($account)) {
                $account = $account['account'] ?? null;
            }

            if (is_string($account) && $account !== '') {
                $this->_subscriptionPlanAccounts[(string)$planId] = $account;
            }
        }
    }

    /**
     * The sales account for a subscription plan's invoice lines, which is the plan's override or the organisation's account.
     */
    public function getSubscriptionAccount(?int $planId): ?string
    {
        if ($planId !== null && isset($this->_subscriptionPlanAccounts[(string)$planId])) {
            return $this->_subscriptionPlanAccounts[(string)$planId];
        }

        return $this->accountSubscriptions;
    }

    public function getSubscriptionPlanAccountRows(): array
    {
        $rows = [];

        $plansService = Commerce::getInstance()->getPlans();
        $plans = $plansService->getAllPlans();

        // Archived plans can still bill existing subscribers, so list any that have their own account.
        foreach (array_keys($this->_subscriptionPlanAccounts) as $planId) {
            $plan = $plansService->getPlanById((int)$planId);

            if ($plan && $plan->isArchived) {
                $plans[] = $plan;
            }
        }

        foreach ($plans as $plan) {
            $name = $plan->isArchived ? Craft::t('commerce-xero', '{name} (archived)', ['name' => $plan->name]) : $plan->name;

            $rows[(string)$plan->id] = [
                // Craft outputs editable table heading cells as raw HTML.
                'plan' => Html::encode($name),
                'account' => $this->_subscriptionPlanAccounts[(string)$plan->id] ?? '',
            ];
        }

        return $rows;
    }

    public function getTaxRates(): array
    {
        if ($this->_taxRates !== null) {
            return $this->_taxRates;
        }

        $this->_taxRates = [];

        try {
            $response = $this->tenantRequest('GET', 'api.xro/2.0/TaxRates');

            foreach ($response['TaxRates'] ?? [] as $taxRate) {
                // Only active rates that Xero allows on sales can be used on an invoice.
                if (($taxRate['Status'] ?? null) !== 'ACTIVE' || !($taxRate['CanApplyToRevenue'] ?? false)) {
                    continue;
                }

                $this->_taxRates[] = [
                    'type' => $taxRate['TaxType'],
                    'name' => $taxRate['Name'] ?? $taxRate['TaxType'],
                    'rate' => (float)($taxRate['DisplayTaxRate'] ?? 0),
                ];
            }
        } catch (Throwable $e) {
            $this->_logApiError($e);
        }

        return $this->_taxRates;
    }

    public function getTaxTypeOptions(): array
    {
        $options = [];

        foreach ($this->getTaxRates() as $taxRate) {
            $options[] = ['label' => $taxRate['name'] . ' (' . $this->_formatRate($taxRate['rate']) . ')', 'value' => $taxRate['type']];
        }

        usort($options, fn($a, $b) => strcmp($a['label'], $b['label']));

        return array_merge([['label' => Craft::t('commerce-xero', 'Not mapped'), 'value' => '']], $options);
    }

    public function getTaxTypeMappingRows(): array
    {
        $commerce = Commerce::getInstance();
        $stores = $commerce->getStores()->getAllStores();
        $rows = [];

        foreach ($stores as $store) {
            foreach ($commerce->getTaxRates()->getAllTaxRates($store->id) as $taxRate) {
                $name = $taxRate->name . ' (' . $this->_formatRate($taxRate->rate * 100) . ')';

                if ($stores->count() > 1) {
                    $name = $store->getName() . ': ' . $name;
                }

                // Craft outputs editable table heading cells as raw HTML.
                $rows[(string)$taxRate->id] = [
                    'taxRate' => Html::encode($name),
                    'appliesTo' => Html::encode($taxRate->getTaxCategory()?->name ?? Craft::t('commerce-xero', 'Whole order')),
                    'zone' => Html::encode($taxRate->getIsEverywhere() ? Craft::t('commerce-xero', 'Everywhere') : $taxRate->getTaxZone()?->name),
                    'taxType' => $this->getMappedTaxType($taxRate->id) ?? '',
                ];
            }
        }

        return $rows;
    }

    public function afterFetchAccessToken(Token $token): void
    {
        $accessToken = $token?->getToken() ?? null;

        // Store the tenant alongside the access token data for later
        if ($accessToken) {
            $values = $token['values'];

            if ($tenants = $this->getOAuthProvider()->getTenants($accessToken)) {
                $values['tenant'] = (array)$this->_getAuthorizedTenant($accessToken, $tenants);
            }

            $token['values'] = $values;
        }
    }

    public function getAuthorizationUrlOptions(): array
    {
        return [
            'scope' => [
                'openid',
                'email',
                'profile',
                'offline_access',
                // Xero apps created from March 2026 reject the broad `accounting.transactions` scope.
                'accounting.invoices',
                'accounting.payments',
                'accounting.settings',
                'accounting.contacts',
            ],
        ];
    }


    // Private Methods
    // =========================================================================

    /**
     * Returns the tenant chosen in the authorisation that issued this token.
     */
    private function _getAuthorizedTenant(AccessTokenInterface $accessToken, array $tenants): ?XeroTenant
    {
        // Xero returns every organisation the user has connected to the app, including those connected earlier. The
        // token came straight from Xero, so its payload can be read without checking the signature.
        $payload = explode('.', $accessToken->getToken())[1] ?? '';
        $claims = Json::decodeIfJson(StringHelper::base64UrlDecode($payload));
        $authEventId = is_array($claims) ? ($claims['authentication_event_id'] ?? null) : null;

        if ($authEventId) {
            foreach ($tenants as $tenant) {
                if ($tenant->authEventId === $authEventId) {
                    return $tenant;
                }
            }
        }

        return $tenants[0] ?? null;
    }

    private function _formatRate(float $rate): string
    {
        return rtrim(rtrim(number_format($rate, 4, '.', ''), '0'), '.') . '%';
    }

    private function _revokeConnection(Token $token, string $connectionId): bool
    {
        try {
            $oauthProvider = $this->getOAuthProvider();
            $oauthProvider->setHttpClient($this->getClient());

            // Use Auth's request path so expired access tokens are refreshed before revocation.
            $oauthProvider->getApiRequest('DELETE', 'connections/' . $connectionId, $token, $this->getRequestOptions($token));

            return true;
        } catch (Throwable $e) {
            // A previous successful revocation can leave local cleanup to be retried.
            if ($this->_isMissingConnectionError($e)) {
                return true;
            }

            $this->_logApiError($e);

            return false;
        }
    }

    private function _isMissingConnectionError(Throwable $e): bool
    {
        if ($e instanceof IdentityProviderException) {
            return (int)$e->getCode() === 404;
        }

        return $e instanceof RequestException && $e->getResponse()?->getStatusCode() === 404;
    }

    private function _logApiError(Throwable $e): void
    {
        $messageText = $e->getMessage();

        // Check for Guzzle errors, which are truncated in the exception `getMessage()`.
        if ($e instanceof RequestException && $e->getResponse()) {
            $messageText = (string)$e->getResponse()->getBody()->getContents();
        }

        Xero::error(Craft::t('commerce-xero', 'API error: “{message}” {file}:{line}', [
            'message' => $messageText,
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]));
    }
}
