<?php

// Run only against a disposable Craft Commerce site, where Xero is installed from this checkout:
// VERBB_XERO_TEST_APP=/path/to/disposable/craft php tests/orders/order-sending-fixture.php
// Nothing is sent to Xero. Database changes are rolled back, apart from a Dummy gateway when the site has none.
use craft\commerce\elements\Order;
use craft\commerce\enums\LineItemType;
use craft\commerce\gateways\Dummy;
use craft\commerce\models\TaxRate;
use craft\commerce\Plugin as Commerce;
use craft\commerce\records\TaxRate as TaxRateRecord;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\enums\CmsEdition;
use craft\helpers\Json;
use craft\helpers\Queue as QueueHelper;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use verbb\auth\clients\xero\provider\exception\XeroProviderException;
use verbb\xero\console\controllers\OrdersController;
use verbb\xero\events\InvoiceEvent;
use verbb\xero\events\OrderEvent;
use verbb\xero\models\Account;
use verbb\xero\models\Organisation;
use verbb\xero\queue\jobs\ReconcileSubscriptionPayments;
use verbb\xero\queue\jobs\SendSubscriptionPaymentToXero;
use verbb\xero\queue\jobs\SendToXero;
use verbb\xero\services\Organisations;
use verbb\xero\services\Service;
use verbb\xero\Xero;
use yii\base\Event;

$appPath = getenv('VERBB_XERO_TEST_APP');

if (!$appPath || !is_file($appPath . '/bootstrap.php')) {
    throw new RuntimeException('Set VERBB_XERO_TEST_APP to a disposable Craft 5 application.');
}

require $appPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

$failures = 0;

function check(bool $condition, string $description): void
{
    global $failures;

    echo ($condition ? 'PASS' : 'FAIL') . " $description\n";
    $failures += $condition ? 0 : 1;
}

// Stands in for a connected organisation, and keeps the invoices and payments Xero would have.
class FakeOrganisation extends Organisation
{
    public string $name = 'Demo';
    public array $invoices = [];
    public array $payments = [];
    public array $rejections = [];
    public bool $uniqueNumbers = false;

    public function getName(): ?string
    {
        return $this->name;
    }

    public function getAccounts(): array
    {
        return [new Account(['code' => '090', 'name' => 'Bank'])];
    }

    public function tenantRequest(string $method = 'GET', string $uri = '', array $options = [])
    {
        $resource = basename($uri);

        if ($method === 'GET' && $resource === 'Contacts') {
            return ['Contacts' => [['ContactID' => 'contact-' . $options['query']['searchTerm'], 'EmailAddress' => $options['query']['searchTerm']]]];
        }

        if ($method === 'GET' && $resource === 'Invoices') {
            return ['Invoices' => array_values(array_filter($this->invoices, fn($invoice) => $invoice['InvoiceNumber'] === $options['query']['InvoiceNumbers']))];
        }

        if ($message = $this->rejections[$resource] ?? null) {
            $this->reject($message);
        }

        return $resource === 'Invoices' ? $this->saveInvoice($options['json']['Invoices'][0]) : $this->savePayment($options['json']['Payments'][0]);
    }

    private function saveInvoice(array $data): array
    {
        $number = $data['InvoiceNumber'] ?? 'INV-' . (count($this->invoices) + 1);
        $existing = $this->invoices[$number] ?? null;

        if ($existing && $this->uniqueNumbers) {
            $this->reject('Invoice # must be unique.');
        }

        if ($existing && $existing['AmountPaid'] > 0) {
            $this->reject('Invoice not of valid status for modification');
        }

        // Xero adds each line's tax to its amount, unless the invoice says its amounts already include tax.
        $isInclusive = ($data['LineAmountTypes'] ?? 'Exclusive') === 'Inclusive';
        $total = array_sum(array_map(fn($line) => $line['Quantity'] * $line['UnitAmount'] - ($line['DiscountAmount'] ?? 0) + ($isInclusive ? 0 : $line['TaxAmount'] ?? 0), $data['LineItems']));

        $this->invoices[$number] = array_merge($data, [
            'InvoiceID' => $existing['InvoiceID'] ?? 'invoice-' . $number,
            'InvoiceNumber' => $number,
            'Status' => $total > 0 || $data['Status'] !== 'AUTHORISED' ? $data['Status'] : 'PAID',
            'Total' => $total,
            'AmountDue' => $total,
            'AmountPaid' => 0,
        ]);

        return ['Invoices' => [$this->invoices[$number]]];
    }

    private function savePayment(array $data): array
    {
        $invoice = &$this->invoices[$data['Invoice']['InvoiceNumber']];

        if ($invoice['Status'] !== 'AUTHORISED' || $data['Amount'] > $invoice['AmountDue']) {
            $this->reject('Payment amount exceeds the amount outstanding on this document');
        }

        $invoice['AmountDue'] -= $data['Amount'];
        $invoice['AmountPaid'] += $data['Amount'];
        $invoice['Status'] = $invoice['AmountDue'] > 0 ? 'AUTHORISED' : 'PAID';
        $this->payments[] = $payment = ['PaymentID' => 'payment-' . (count($this->payments) + 1), 'Amount' => $data['Amount']];

        return ['Payments' => [$payment]];
    }

    private function reject(string $message): never
    {
        $response = new Response(400, [], Json::encode([
            'Type' => 'ValidationException',
            'Message' => 'A validation exception occurred',
            'Elements' => [['ValidationErrors' => [['Message' => $message]]]],
        ]));

        // Auth can raise either of these, depending on whether Guzzle or the Xero provider notices the error first.
        throw $this->uniqueNumbers ? new XeroProviderException('A validation exception occurred', 400, $response) : new ClientException('Client error', new Request('POST', 'https://api.xero.test'), $response);
    }
}

function organisation(string $name = 'Demo', array $config = []): FakeOrganisation
{
    return new FakeOrganisation(array_merge([
        'name' => $name,
        'enabled' => true,
        'createPayments' => true,
        'accountSales' => '200',
        'accountReceivable' => '090',
        'accountShipping' => '425',
    ], $config));
}

function useOrganisations(FakeOrganisation ...$organisations): void
{
    Xero::$plugin->set('organisations', new class($organisations) extends Organisations {
        public function __construct(private array $_enabled)
        {
            parent::__construct();
        }

        public function getAllEnabledOrganisations(): array
        {
            return $this->_enabled;
        }
    });
}

function paidOrder(float $price = 50, bool $isTaxable = false): Order
{
    $commerce = Commerce::getInstance();
    $order = new Order();
    $order->storeId = $commerce->getStores()->getPrimaryStore()->id;
    $order->number = $commerce->getCarts()->generateCartNumber();
    $order->gatewayId = gateway()->id;
    $order->setEmail('buyer-' . bin2hex(random_bytes(4)) . '@example.test');

    $lineItem = $commerce->getLineItems()->create($order, ['qty' => 1], LineItemType::Custom);
    $lineItem->setSku('test');
    $lineItem->setPrice($price);
    $lineItem->taxCategoryId = $commerce->getTaxCategories()->getDefaultTaxCategory()->id;
    $lineItem->shippingCategoryId = $commerce->getShippingCategories()->getDefaultShippingCategory($order->storeId)->id;
    $lineItem->description = 'Test item';
    $lineItem->setIsTaxable($isTaxable);
    $order->setLineItems([$lineItem]);

    if (!Craft::$app->getElements()->saveElement($order, false) || !$order->markAsComplete()) {
        throw new RuntimeException('Unable to create the test order.');
    }

    if ($price > 0) {
        $transaction = $commerce->getTransactions()->createTransaction($order, null, TransactionRecord::TYPE_PURCHASE);
        $transaction->status = TransactionRecord::STATUS_SUCCESS;
        $transaction->reference = 'txn';
        $commerce->getTransactions()->saveTransaction($transaction);
    }

    $order->updateOrderPaidInformation();

    return $order;
}

function taxRate(bool $include): TaxRate
{
    $commerce = Commerce::getInstance();
    $taxRate = new TaxRate([
        'storeId' => $commerce->getStores()->getPrimaryStore()->id,
        'name' => 'Test tax',
        'rate' => 0.1,
        'include' => $include,
        'taxable' => TaxRateRecord::TAXABLE_PRICE,
        'taxCategoryId' => $commerce->getTaxCategories()->getDefaultTaxCategory()->id,
    ]);

    if (!$commerce->getTaxRates()->saveTaxRate($taxRate)) {
        throw new RuntimeException('Unable to create the test tax rate. ' . Json::encode($taxRate->getErrors()));
    }

    return $taxRate;
}

function gateway(): Dummy
{
    $gateways = Commerce::getInstance()->getGateways();

    foreach ($gateways->getAllGateways() as $gateway) {
        if ($gateway instanceof Dummy) {
            return $gateway;
        }
    }

    $gateway = new Dummy(['name' => 'Dummy', 'handle' => 'dummy']);
    $gateways->saveGateway($gateway);

    return $gateways->getGatewayByHandle('dummy');
}

// Returns the job's error, or null when it completes.
function runJob(Order $order): ?string
{
    try {
        (new SendToXero(['orderId' => $order->id]))->execute(Craft::$app->getQueue());

        return null;
    } catch (Throwable $e) {
        return $e->getMessage();
    }
}

// Craft Solo only allows one user, and each order has its own customer.
Craft::$app->edition = CmsEdition::Pro;

gateway();
$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $order = paidOrder();
    useOrganisations($org = organisation());
    $sentEvents = 0;
    Event::on(Service::class, Service::EVENT_AFTER_SEND_ORDER, function() use (&$sentEvents) {
        $sentEvents++;
    });

    check($order->isPaid && $order->reference, 'the test order is paid and has a reference');
    check(runJob($order) === null && count($org->payments) === 1 && $sentEvents === 1, 'an order that’s sent completes the job');
    check(runJob($order) === null && count($org->invoices) === 1 && count($org->payments) === 1, 'sending a paid order again doesn’t fail or add anything');

    // Xero rejecting each step
    $order = paidOrder();
    $number = $order->reference;
    useOrganisations($org = organisation('Demo', ['rejections' => ['Invoices' => 'Account code ‘200’ is not a valid code for this document.']]));
    $error = runJob($order);
    check($error !== null && str_contains($error, 'Account code ‘200’ is not a valid code') && str_contains($error, 'Demo') && str_contains($error, (string)$order->id), 'a rejected invoice fails the job with Xero’s message, the organisation and the order');
    $org->rejections = [];
    check(runJob($order) === null && count($org->invoices) === 1 && count($org->payments) === 1, 'retrying after a rejected invoice sends the order');

    foreach ([false, true] as $uniqueNumbers) {
        $label = $uniqueNumbers ? ' when Xero refuses a number it has' : '';
        $order = paidOrder();
        useOrganisations($org = organisation('Demo', ['uniqueNumbers' => $uniqueNumbers, 'rejections' => ['Payments' => 'Account could not be found']]));
        check(str_contains((string)runJob($order), 'Account could not be found'), "a rejected payment fails the job$label");
        $org->rejections = [];
        check(runJob($order) === null && count($org->invoices) === 1 && count($org->payments) === 1, "retrying after a rejected payment adds the payment to the same invoice$label");

        // One organisation working and another failing
        $order = paidOrder();
        $first = organisation('First', ['uniqueNumbers' => $uniqueNumbers]);
        $second = organisation('Second', ['uniqueNumbers' => $uniqueNumbers, 'rejections' => ['Invoices' => 'Nope']]);
        useOrganisations($first, $second);
        check(str_contains((string)runJob($order), 'Second'), "the failing organisation is named$label");
        $second->rejections = [];
        check(runJob($order) === null && count($first->payments) === 1 && count($second->payments) === 1, "retrying sends to the failed organisation without paying the first one twice$label");
    }

    // Another customer's invoice with the same number
    $order = paidOrder();
    $other = ['InvoiceID' => 'other', 'InvoiceNumber' => $order->reference, 'Contact' => ['ContactID' => 'someone-else'], 'CurrencyCode' => $order->paymentCurrency, 'Status' => 'PAID', 'AmountDue' => 0, 'AmountPaid' => 50];
    useOrganisations($org = organisation('Demo', ['uniqueNumbers' => true, 'invoices' => [$order->reference => $other]]));
    check(runJob($order) !== null && $org->invoices[$order->reference] === $other, 'another customer’s invoice with the same number fails the job');

    // The console command
    $order = paidOrder();
    useOrganisations($org = organisation('Demo', ['rejections' => ['Invoices' => 'Nope']]));
    $controller = new class('orders', Xero::$plugin) extends OrdersController {
        public string $errors = '';

        public function stderr($string)
        {
            $this->errors .= $string;

            return strlen($string);
        }
    };
    $controller->orderId = $order->id;
    check($controller->actionSend() !== 0 && str_contains($controller->errors, 'Demo: Nope'), 'the console command shows why an order wasn’t sent');
    $org->rejections = [];
    check($controller->actionSend() === 0 && $controller->actionSend() === 0, 'the console command succeeds for an order that’s already sent');

    // Configuration
    $order = paidOrder();
    useOrganisations($org = organisation('Demo', ['accountReceivable' => '999']));
    check(str_contains((string)runJob($order), '999'), 'a payment account that isn’t in Xero fails the job');
    useOrganisations($org = organisation('Demo', ['createPayments' => false]));
    check(runJob($order) === null && count($org->invoices) === 1 && !$org->payments, 'an organisation that doesn’t create payments completes the job');

    foreach (['DRAFT', 'SUBMITTED'] as $status) {
        useOrganisations($org = organisation('Demo', ['accountInvoiceStatus' => $status]));
        check(runJob($order) === null && count($org->invoices) === 1 && !$org->payments, "a $status invoice is sent without a payment");
    }

    $order = paidOrder(0);
    useOrganisations($org = organisation());
    check($order->isPaid && runJob($order) === null && count($org->invoices) === 1 && !$org->payments, 'a free order is sent without a payment');

    // Nothing to send
    useOrganisations();
    check(runJob($order) === null, 'a site with no enabled organisations completes the job');
    $order = paidOrder();
    useOrganisations($org = organisation());
    $cancel = function(OrderEvent $event) {
        $event->isValid = false;
    };
    Event::on(Service::class, Service::EVENT_BEFORE_SEND_ORDER, $cancel);
    check(runJob($order) === null && !$org->invoices, 'an order cancelled by an event completes the job');
    Event::off(Service::class, Service::EVENT_BEFORE_SEND_ORDER, $cancel);
    Craft::$app->getElements()->deleteElement($order);
    check(runJob($order) === null && !$org->invoices, 'an order that’s no longer eligible completes the job');

    // Custom numbers
    $order = paidOrder();
    useOrganisations($org = organisation('Demo', ['rejections' => ['Payments' => 'Nope']]));
    $rename = function(InvoiceEvent $event) {
        $event->invoice['InvoiceNumber'] = 'WEB-' . $event->order->id;
    };
    Event::on(Service::class, Service::EVENT_BEFORE_CREATE_INVOICE, $rename);
    runJob($order);
    $org->rejections = [];
    check(runJob($order) === null && runJob($order) === null && array_keys($org->invoices) === ['WEB-' . $order->id] && count($org->payments) === 1, 'a number set by an event is used to find the invoice');
    Event::off(Service::class, Service::EVENT_BEFORE_CREATE_INVOICE, $rename);

    // Tax, where the invoice has to total the same as the order
    $taxRates = Commerce::getInstance()->getTaxRates();
    $taxRates->getAllTaxRates(Commerce::getInstance()->getStores()->getPrimaryStore()->id)->each(fn(TaxRate $taxRate) => $taxRates->deleteTaxRateById($taxRate->id));

    foreach ([true, false] as $include) {
        $taxRate = taxRate($include);
        $order = paidOrder(110, true);
        $isTotalled = fn(FakeOrganisation $org): bool => runJob($order) === null && round($org->invoices[$order->reference]['Total'], 2) === round($order->getTotalPrice(), 2) && $org->payments;
        $lineItemTax = $include ? 'Inclusive' : 'Exclusive';
        $label = $include ? 'included' : 'added';

        check(round($order->getTotalPrice(), 2) === ($include ? 110.0 : 121.0), "the test order has $label tax");
        useOrganisations($org = organisation('Demo', ['accountLineItemTax' => $lineItemTax, 'taxTypeMapping' => [$taxRate->id => 'OUTPUT']]));
        check($isTotalled($org) && $org->invoices[$order->reference]['LineAmountTypes'] === $lineItemTax, "a mapped rate for $label tax is sent as $lineItemTax and totals the same as the order");
        useOrganisations($org = organisation('Demo', ['accountLineItemTax' => 'Inclusive']));
        check($isTotalled($org), "an Inclusive organisation without mapped rates totals the same as an order with $label tax");

        $taxRates->deleteTaxRateById($taxRate->id);
    }

    // The real queue
    $order = paidOrder();
    useOrganisations($org = organisation('Demo', ['rejections' => ['Invoices' => 'Nope']]));
    $queue = Craft::$app->getQueue();
    $queue->releaseAll();
    QueueHelper::push(new SendToXero(['orderId' => $order->id]));
    $queue->run();
    $jobs = $queue->getJobInfo();
    check($queue->getTotalFailed() === 1 && str_contains((string)$jobs[0]['error'], 'Nope'), 'the queue shows the failed order');
    $org->rejections = [];
    $queue->retryAll();
    $queue->run();
    check($queue->getTotalJobs() == 0 && count($org->payments) === 1, 'retrying from the queue sends the order');

    // Craft doesn’t load a disabled plugin, so it has no instance or translations.
    $order = paidOrder();
    useOrganisations($org = organisation());
    $waiting = [
        'Send Order to Xero' => new SendToXero(['orderId' => $order->id]),
        'Send subscription payment to Xero' => new SendSubscriptionPaymentToXero(['subscriptionPaymentId' => 0]),
        'Check for subscription payments missing from Xero' => new ReconcileSubscriptionPayments(),
    ];
    $queue->releaseAll();
    array_walk($waiting, fn($job) => QueueHelper::push($job));
    $plugin = Xero::$plugin;
    $i18n = Craft::$app->getI18n();
    $translations = $i18n->translations['commerce-xero'];
    $error = null;
    check(array_map(fn($job) => $job->getDescription(), array_values($waiting)) === array_keys($waiting), 'the jobs have their usual names');

    try {
        Xero::$plugin = null;
        unset($i18n->translations['commerce-xero']);
        $queue->run();
        $names = array_map(fn($job) => $job->getDescription(), array_values($waiting));
    } catch (Throwable $e) {
        $error = $e->getMessage();
        $names = [];
    } finally {
        Xero::$plugin = $plugin;
        $i18n->translations['commerce-xero'] = $translations;
    }

    check($error === null, 'waiting jobs don’t stop the queue while Xero is disabled' . ($error ? " ($error)" : ''));
    check($names === array_keys($waiting), 'the jobs keep their names while Xero is disabled');
    check($queue->getTotalFailed() === 3 && !$org->invoices, 'waiting jobs are kept, and nothing is sent, while Xero is disabled');
    $queue->retryAll();
    $queue->run();
    check(count($org->invoices) === 1 && count($org->payments) === 1, 'retrying once Xero is enabled again sends the order');
} finally {
    $transaction->rollBack();
}

echo $failures ? "\n$failures failed\n" : "Xero order sending fixture passed.\n";
exit($failures ? 1 : 0);
