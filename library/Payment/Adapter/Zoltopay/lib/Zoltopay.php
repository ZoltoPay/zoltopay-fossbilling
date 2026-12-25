<?php
/**
 * Zoltopay API client shared by all CMS modules.
 *
 * The build script copies this file into every module and gives it the module's own
 * namespace, so two modules on one site never clash. Edit only the copy in modules/lib.
 *
 * @license MIT
 */

namespace Zoltopay\Fossbilling;

class ApiException extends \RuntimeException
{
}

/** One Zoltopay invoice, always as returned by the API (never as claimed by a webhook body). */
final class Invoice
{
    /** @var int */
    public $id;
    /** @var string */
    public $orderId;
    /** @var string */
    public $amount;
    /** @var string */
    public $currency;
    /** @var string */
    public $status;
    /** @var string */
    public $payUrl;
    /** @var int Unix time, 0 when the invoice never expires */
    public $expiresAt;

    public function __construct(array $data)
    {
        foreach (array('id', 'order_id', 'amount', 'currency', 'status') as $field) {
            if (!isset($data[$field]) || !is_scalar($data[$field]) || (string) $data[$field] === '') {
                throw new ApiException('Zoltopay: unexpected API response (no ' . $field . ')');
            }
        }
        if (!is_numeric($data['amount']) || (float) $data['amount'] <= 0) { // some shops take 0 for "the whole balance"
            throw new ApiException('Zoltopay: unexpected API response (wrong amount)');
        }
        $this->id = (int) $data['id'];
        $this->orderId = (string) $data['order_id'];
        $this->amount = (string) $data['amount'];
        $this->currency = strtoupper((string) $data['currency']);
        $this->status = strtoupper((string) $data['status']);
        $this->payUrl = isset($data['pay_url']) ? (string) $data['pay_url'] : '';
        $this->expiresAt = empty($data['expires_at']) ? 0 : (int) strtotime((string) $data['expires_at']);
    }

    public function isPaid()
    {
        return $this->status === 'PAID' || $this->status === 'OVERPAID';
    }

    public function isUnderpaid()
    {
        return $this->status === 'UNDERPAID';
    }

    /** The customer can no longer pay it: a new attempt is needed. */
    public function isExpired()
    {
        return $this->status === 'EXPIRED' || $this->status === 'FAILED'
            || ($this->status === 'NEW' && $this->expiresAt > 0 && $this->expiresAt <= time());
    }

    /** The invoice was issued for exactly this amount and currency. */
    public function matches($amount, $currency)
    {
        return Client::money($this->amount) === Client::money($amount)
            && $this->currency === strtoupper((string) $currency);
    }

    /** Stable id for the shop's payment records. */
    public function transactionId()
    {
        return 'zoltopay-' . $this->id;
    }
}

/**
 * Shop order number <-> Zoltopay order_id: "<platform>-<site>-<order>[-<attempt>]".
 * <site> keeps a staging copy or a second shop with the same API key from sharing invoices.
 */
final class OrderRef
{
    /** @var string */
    private $prefix;

    public function __construct($platform, $siteUrl)
    {
        $site = preg_replace('~^(https?:)?//(www\.)?~', '', strtolower(trim((string) $siteUrl)));
        $this->prefix = $platform . '-' . substr(hash('sha256', rtrim($site, '/')), 0, 8) . '-';
    }

    public function make($orderId, $attempt = 1)
    {
        return $this->prefix . (int) $orderId . ($attempt > 1 ? '-' . (int) $attempt : '');
    }

    /** @return int Shop order id, 0 when the reference belongs to another shop. */
    public function parse($ref)
    {
        return preg_match('/^' . preg_quote($this->prefix, '/') . '([1-9]\d*)(?:-\d+)?$/', (string) $ref, $m) ? (int) $m[1] : 0;
    }
}

final class Client
{
    const API_URL = 'https://zoltopay.com/gw';
    const FIAT = array('USD', 'EUR', 'RUB', 'UAH', 'KZT', 'TRY', 'GBP', 'AED', 'CNY', 'INR');
    const MAX_ATTEMPTS = 30;

    /** @var string */
    private $apiKey;
    /** @var string */
    private $userAgent;
    /** @var callable|null */
    private $transport;

    /**
     * @param string        $apiKey
     * @param string        $userAgent e.g. "Zoltopay-WHMCS/1.0.1"
     * @param callable|null $transport fn(string $method, string $url, array $headers, ?string $body): array{0:int,1:string}
     */
    public function __construct($apiKey, $userAgent, $transport = null)
    {
        $this->apiKey = trim((string) $apiKey);
        $this->userAgent = (string) $userAgent;
        $this->transport = $transport;
        if ($this->apiKey === '') {
            throw new ApiException('Zoltopay: API key is not set');
        }
    }

    public static function supports($currency)
    {
        return in_array(strtoupper((string) $currency), self::FIAT, true);
    }

    /** Amount with two decimals and a dot: every supported currency has two. */
    public static function money($amount)
    {
        return number_format(round((float) $amount, 2), 2, '.', '');
    }

    /**
     * Webhook body -> Zoltopay invoice id. Checks the signature first.
     *
     * @return int|null null: valid signature, but the event is not about an invoice (nothing to do)
     * @throws ApiException on a missing secret or wrong signature: answer 401
     */
    public static function webhookInvoiceId($rawBody, $signature, $secret)
    {
        $secret = trim((string) $secret);
        $expected = hash_hmac('sha256', (string) $rawBody, $secret);
        if ($secret === '' || !is_string($signature) || !hash_equals($expected, strtolower(trim($signature)))) {
            throw new ApiException('Zoltopay: wrong webhook signature');
        }
        $data = json_decode((string) $rawBody, true);

        return is_array($data) && !empty($data['invoice_id']) && !empty($data['order_id']) ? (int) $data['invoice_id'] : null;
    }

    /** Checks the API key: throws ApiException when it does not work. */
    public function ping()
    {
        list($code, $data) = $this->request('GET', '/v1/balance');
        if ($code !== 200) {
            throw self::error($code, $data);
        }
    }

    public function invoice($id)
    {
        list($code, $data) = $this->request('GET', '/v1/invoices/' . (int) $id);
        if ($code !== 200) {
            throw self::error($code, $data);
        }

        return new Invoice($data);
    }

    /**
     * Invoice the customer should pay now. Repeated calls return the same invoice while it is
     * payable, and open the next attempt when it has expired or the order total has changed.
     *
     * The result may already be paid or underpaid (e.g. the webhook was lost): check the status
     * before sending the customer to payUrl.
     */
    public function checkout(OrderRef $ref, $orderId, $amount, $currency, $returnUrl = '', $email = '')
    {
        $body = array('amount' => self::money($amount), 'currency' => strtoupper((string) $currency));
        if (!self::supports($body['currency'])) {
            throw new ApiException('Zoltopay: currency ' . $body['currency'] . ' is not supported');
        }
        if (strpos((string) $returnUrl, 'https://') === 0) { // the API accepts only https
            $body['return_url'] = (string) $returnUrl;
        }
        if ((string) $email !== '') {
            $body['email'] = (string) $email;
        }
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            $body['order_id'] = $ref->make($orderId, $attempt);
            list($code, $data) = $this->request('POST', '/v1/invoices', $body);
            if ($code === 409) { // the total has changed since this attempt
                continue;
            }
            if ($code !== 200 && $code !== 201) {
                throw self::error($code, $data);
            }
            $invoice = new Invoice($data);
            if (!$invoice->matches($amount, $currency) || $invoice->isExpired()) {
                continue;
            }
            if (strpos($invoice->payUrl, 'https://') !== 0) {
                throw new ApiException('Zoltopay: no payment page in the API response');
            }

            return $invoice;
        }
        throw new ApiException('Zoltopay: too many payment attempts for this order');
    }

    private static function error($code, array $data)
    {
        $text = isset($data['error']) && is_string($data['error']) ? $data['error'] : 'HTTP ' . $code;

        return new ApiException('Zoltopay: ' . $text, (int) $code);
    }

    /** @return array{0:int,1:array} */
    private function request($method, $path, $body = null)
    {
        $headers = array(
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept' => 'application/json',
            'User-Agent' => $this->userAgent,
        );
        $json = null;
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $json = json_encode($body);
        }
        $send = $this->transport !== null ? $this->transport : array(__CLASS__, 'curl');
        list($code, $raw) = call_user_func($send, $method, self::API_URL . $path, $headers, $json);
        $data = json_decode((string) $raw, true);

        return array((int) $code, is_array($data) ? $data : array());
    }

    /** @internal default transport */
    public static function curl($method, $url, array $headers, $body)
    {
        $lines = array();
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
        ));
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }
        if ($raw === false) {
            throw new ApiException('Zoltopay: ' . $error);
        }

        return array($code, (string) $raw);
    }
}

/** Customer-facing texts for platforms where a module has no language files of its own. */
final class Texts
{
    public static function get($key, $russian = false)
    {
        $texts = array(
            'pay' => array('Pay with cryptocurrency', 'Оплатить криптовалютой'),
            'paid' => array('Payment received. The invoice will be updated in a minute.', 'Оплата получена. Счёт обновится в течение минуты.'),
            'underpaid' => array('Only a part of the amount has been received. Please contact support.', 'Поступила только часть суммы. Обратитесь в поддержку.'),
            'currency' => array('Cryptocurrency payment is not available for this currency.', 'Для этой валюты оплата криптовалютой недоступна.'),
            'error' => array('Cryptocurrency payment is temporarily unavailable. Please try again later.', 'Оплата криптовалютой временно недоступна. Попробуйте позже.'),
        );

        return $texts[$key][$russian ? 1 : 0];
    }
}
