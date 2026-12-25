<?php
/**
 * Zoltopay: cryptocurrency payments for FOSSBilling.
 *
 * @license MIT
 */

use Zoltopay\Fossbilling\ApiException;
use Zoltopay\Fossbilling\Client;
use Zoltopay\Fossbilling\Invoice;
use Zoltopay\Fossbilling\OrderRef;
use Zoltopay\Fossbilling\Texts;

require_once __DIR__ . '/lib/compat.php';
if (is_file(__DIR__ . '/lib/Zoltopay.php')) {
    require_once __DIR__ . '/lib/Zoltopay.php';
}

class Payment_Adapter_Zoltopay implements FOSSBilling\InjectionAwareInterface, FOSSBilling\Payment\JsonWebhookAuthenticatorInterface
{
    const VERSION = '1.0.1';

    /** @var array */
    private $config;
    /** @var Pimple\Container|null */
    private $di;
    /** @var callable|null replaced only by the module's tests */
    public $transport;

    public function __construct($config)
    {
        // FOSSBilling builds every enabled adapter just to list payment methods, so a missing
        // key must not throw here. It is reported when the gateway is used.
        $this->config = is_array($config) ? $config : array();
    }

    public function setDi(Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Pimple\Container
    {
        return $this->di;
    }

    public static function getConfig()
    {
        return array(
            'supports_one_time_payments' => true,
            'supports_subscriptions' => false,
            'description' => 'Create a separate store for this site in the Zoltopay dashboard, paste its API key and '
                . 'webhook secret here, then set the IPN callback URL shown on this page as the Callback URL of the store. '
                . 'Supported invoice currencies: ' . implode(', ', Client::FIAT) . '.',
            'logo' => array('logo' => 'Zoltopay/logo.png', 'height' => '50px', 'width' => '50px'),
            'form' => array(
                'api_key' => array('password', array('label' => 'API key', 'required_when' => array('enabled' => true), 'secret' => true)),
                'webhook_secret' => array('password', array('label' => 'Webhook secret', 'required_when' => array('enabled' => true), 'secret' => true)),
            ),
        );
    }

    public static function getSecretFields()
    {
        return array('api_key', 'webhook_secret');
    }

    public function getHtml($api_admin, $invoice_id, $subscription)
    {
        $invoice = $this->loadInvoice((int) $invoice_id);
        $data = $this->invoices()->toApiArray($invoice, true);
        if ($data['status'] !== 'unpaid') {
            return $this->message('paid');
        }
        if (!Client::supports($data['currency'])) {
            return $this->message('currency');
        }
        try {
            $payment = $this->client()->checkout($this->ref(), $data['id'], $data['total'], $data['currency'], $this->value('return_url'));
            if ($payment->isPaid()) { // the webhook was lost or is on its way
                $this->replayWebhook($payment, (int) $data['id']);

                return $this->message('paid');
            }
        } catch (Exception $e) {
            $this->log($e->getMessage());

            return $this->message('error');
        }
        if ($payment->isUnderpaid()) {
            return $this->message('underpaid');
        }
        $url = htmlspecialchars($payment->payUrl, ENT_QUOTES);
        $html = '<a class="btn btn-primary" href="' . $url . '">' . htmlspecialchars(Texts::get('pay', $this->isRussian()), ENT_QUOTES) . '</a>';
        if (!empty($this->config['auto_redirect'])) {
            $html .= '<script>window.location.href = ' . json_encode($payment->payUrl, JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>';
        }

        return $html;
    }

    /** Called by FOSSBilling releases that check JSON webhooks before storing them. */
    public function authenticateJsonWebhook(array $data): void
    {
        $this->webhookInvoiceId($data);
    }

    /** FOSSBilling answers with the exception code as the HTTP status: anything but 2xx makes Zoltopay repeat the webhook. */
    public function processTransaction($api_admin, $id, $data, $gateway_id)
    {
        try {
            $zoltopayId = $this->webhookInvoiceId((array) $data);
        } catch (ApiException $e) {
            throw new ApiException($e->getMessage(), 401);
        }
        try {
            $this->process((int) $id, $zoltopayId, (int) $gateway_id);
        } catch (Exception $e) {
            throw new ApiException($e->getMessage(), 503, $e);
        }
    }

    private function process($id, $zoltopayId, $gateway_id)
    {
        if ($zoltopayId === null) {
            $this->update($id, array('status' => 'processed', 'note' => 'Zoltopay: nothing to do for this event'));

            return;
        }
        $payment = $this->fetch($zoltopayId);
        $invoiceId = $this->ref()->parse($payment->orderId);
        if ($invoiceId === 0) {
            $this->update($id, array('status' => 'processed', 'note' => 'Zoltopay: order of another shop'));

            return;
        }
        $fields = array(
            'invoice_id' => $invoiceId,
            'txn_id' => $payment->transactionId(),
            'amount' => Client::money($payment->amount),
            'currency' => $payment->currency,
            'type' => 'payment',
        );
        if (!$payment->isPaid()) {
            $fields['txn_status'] = strtolower($payment->status);
            $fields['status'] = 'processed';
            $fields['note'] = $payment->isUnderpaid()
                ? 'Zoltopay: underpaid, check the payment in the Zoltopay dashboard'
                : 'Zoltopay: not paid yet';
            unset($fields['txn_id']); // FOSSBilling would take the later "paid" webhook for a duplicate
            $this->update($id, $fields);

            return;
        }
        $this->locked('zoltopay_' . $payment->id, function () use ($id, $invoiceId, $payment, $fields, $gateway_id) {
            $this->settle($id, $invoiceId, $payment, $fields, $gateway_id);
        });
    }

    /** Under PHP-FPM FOSSBilling has already answered 200, so nobody will repeat the webhook: try again here. */
    private function fetch($zoltopayId)
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->client()->invoice($zoltopayId);
            } catch (ApiException $e) {
                $temporary = $e->getCode() === 0 || $e->getCode() >= 500;
                if (!$temporary || $attempt >= 3 || !function_exists('fastcgi_finish_request')) {
                    throw $e;
                }
                sleep(5);
            }
        }
    }

    private function settle($id, $invoiceId, Invoice $payment, array $fields, $gatewayId)
    {
        $invoice = $this->loadInvoice($invoiceId);
        $data = $this->invoices()->toApiArray($invoice, true);
        if (strtoupper($data['currency']) !== $payment->currency) {
            throw new Payment_Exception('Zoltopay: payment currency does not match the invoice');
        }
        // "credited" is written right after the money: a repeat after a failure adds nothing twice.
        $credited = $this->di['dbal']->fetchOne(
            'SELECT id FROM `transaction` WHERE gateway_id = ? AND txn_id = ? AND txn_status = ?',
            array($gatewayId, $payment->transactionId(), 'credited')
        );
        if (!$credited) {
            $this->di['mod_service']('Client')->addFunds(
                $this->loadClient((int) $data['client_id']),
                $fields['amount'],
                'Zoltopay payment ' . $payment->id . ' for invoice #' . $invoiceId,
                array('type' => 'transaction', 'rel_id' => (string) $id)
            );
            $this->update($id, $fields + array('txn_status' => 'credited'));
        }
        if ($data['status'] === 'unpaid' && (float) $payment->amount + 0.005 >= (float) $data['total']) {
            if ($this->invoices()->isInvoiceTypeDeposit($invoice)) {
                $this->invoices()->markAsPaid($invoice);
            } else {
                if (!$this->di['dbal']->fetchOne('SELECT approved FROM invoice WHERE id = ?', array($invoiceId))) {
                    $this->invoices()->approveInvoice($invoice, array('use_credits' => false));
                }
                $this->invoices()->payInvoiceWithCredits($invoice);
            }
            if ($this->di['dbal']->fetchOne('SELECT status FROM invoice WHERE id = ?', array($invoiceId)) !== 'paid') {
                throw new Payment_Exception('Zoltopay: the money is on the client balance, but the invoice was not marked paid');
            }
            $note = 'Zoltopay: invoice paid';
        } else {
            $note = $credited ? 'Zoltopay: already recorded' : 'Zoltopay: added to the client balance';
        }
        $this->update($id, array('invoice_id' => $invoiceId, 'status' => 'processed', 'note' => $note));
    }

    /** Runs a payment the shop has not heard about through the usual webhook path. */
    private function replayWebhook(Invoice $payment, $invoiceId)
    {
        $body = json_encode(array('invoice_id' => $payment->id, 'order_id' => $payment->orderId));
        $this->di['mod_service']('Invoice', 'Transaction')->createAndProcess(array(
            'gateway_id' => (int) $this->config['gateway_id'],
            'invoice_id' => $invoiceId,
            'skip_validation' => true,
            'source' => 'zoltopay',
            'http_raw_post_data' => $body,
            'server' => array('HTTP_X_SIGNATURE' => hash_hmac('sha256', $body, trim($this->value('webhook_secret')))),
        ));
    }

    private function webhookInvoiceId(array $data)
    {
        return Client::webhookInvoiceId(
            isset($data['http_raw_post_data']) ? $data['http_raw_post_data'] : '',
            isset($data['server']['HTTP_X_SIGNATURE']) ? $data['server']['HTTP_X_SIGNATURE'] : null,
            $this->value('webhook_secret')
        );
    }

    private function client()
    {
        return new Client($this->value('api_key'), 'Zoltopay-FOSSBilling/' . self::VERSION, $this->transport);
    }

    private function ref()
    {
        return new OrderRef('fossbilling', SYSTEM_URL);
    }

    private function value($name)
    {
        return isset($this->config[$name]) ? (string) $this->config[$name] : '';
    }

    private function invoices()
    {
        return $this->di['mod_service']('Invoice');
    }

    private function loadInvoice($id)
    {
        return $this->load('Invoice', 'Box\Mod\Invoice\Entity\Invoice', $id);
    }

    private function loadClient($id)
    {
        return $this->load('Client', 'Box\Mod\Client\Entity\Client', $id);
    }

    /** Up to 0.8 invoices are RedBean models, later releases use Doctrine entities. */
    private function load($model, $entity, $id)
    {
        $object = class_exists('Box\Mod\Invoice\Entity\Invoice')
            ? $this->di['em']->getRepository($entity)->find($id)
            : $this->di['db']->load($model, $id);
        if (!$object) {
            throw new Payment_Exception('Zoltopay: ' . $model . ' ' . $id . ' not found');
        }

        return $object;
    }

    private function update($id, array $fields)
    {
        $fields['error'] = null;
        $fields['error_code'] = null;
        $fields['updated_at'] = date('Y-m-d H:i:s');
        $this->di['dbal']->update('`transaction`', $fields, array('id' => $id));
    }

    private function locked($name, callable $work)
    {
        if ((int) $this->di['dbal']->fetchOne('SELECT GET_LOCK(?, 10)', array($name)) !== 1) {
            throw new Payment_Exception('Zoltopay: this payment is being processed by another request');
        }
        try {
            $work();
        } finally {
            $this->di['dbal']->fetchOne('SELECT RELEASE_LOCK(?)', array($name));
        }
    }

    private function message($key)
    {
        return '<div class="alert alert-info">' . htmlspecialchars(Texts::get($key, $this->isRussian()), ENT_QUOTES) . '</div>';
    }

    private function isRussian()
    {
        try {
            $locale = FOSSBilling\i18n::getActiveLocale($this->di['request']);
        } catch (Throwable $e) { // the signature differs between releases: English is a fine fallback
            return false;
        }

        return strpos((string) $locale, 'ru') === 0;
    }

    private function log($message)
    {
        if (isset($this->di['logger'])) {
            $this->di['logger']->warning('%s', $message);
        }
    }
}
