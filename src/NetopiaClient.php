<?php

declare(strict_types=1);

namespace Kernaris\Netopia;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use DomainException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use InvalidArgumentException;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;
use SensitiveParameter;
use UnexpectedValueException;

use function array_is_list;
use function base64_encode;
use function filter_var;
use function hash;
use function hash_equals;
use function in_array;
use function is_array;
use function is_finite;
use function is_float;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function openssl_pkey_get_details;
use function openssl_pkey_get_public;
use function parse_url;
use function preg_match;
use function round;
use function strlen;
use function trim;

use const FILTER_VALIDATE_URL;
use const JSON_THROW_ON_ERROR;
use const OPENSSL_KEYTYPE_RSA;
use const PHP_URL_HOST;
use const PHP_URL_PORT;

final readonly class NetopiaClient
{
    // Keep cent values below the precision limit of the provider's JSON numbers.
    private const int MAX_AMOUNT_MINOR = 9_999_999_999_999;

    private Key $notificationKey;

    public function __construct(
        private ClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        #[SensitiveParameter] private string $apiKey,
        private string $posSignature,
        string $notificationPublicKey,
        private Environment $environment = Environment::Sandbox,
    ) {
        if ($apiKey === '' || preg_match('/[\x00-\x20\x7f]/', $apiKey) !== 0) {
            throw new InvalidArgumentException('Invalid NETOPIA API key.');
        }

        if (!self::isReference($posSignature) || strlen($posSignature) > 64) {
            throw new InvalidArgumentException('Invalid NETOPIA POS signature.');
        }

        $key = openssl_pkey_get_public($notificationPublicKey);
        $details = $key === false
            ? false
            : openssl_pkey_get_details($key);
        if (
            $key === false
            || $details === false
            || $details['type'] !== OPENSSL_KEYTYPE_RSA
            || $details['bits'] < 2048
        ) {
            throw new InvalidArgumentException('A NETOPIA RSA public key or certificate is required.');
        }

        $this->notificationKey = new Key($key, 'RS512');
    }

    public function startPayment(
        string $orderId,
        int $amountMinor,
        string $currency,
        string $description,
        #[SensitiveParameter] BillingAddress $billing,
        string $notifyUrl,
        string $returnUrl,
        string $language = 'ro',
    ): HostedPayment {
        if (!self::isReference($orderId) || !self::isAmount($amountMinor) || !self::isCurrency($currency)) {
            throw new InvalidArgumentException('Invalid order reference, amount or currency.');
        }

        if (trim($description) === '' || preg_match('/\A[a-z]{2}\z/', $language) !== 1) {
            throw new InvalidArgumentException('Invalid payment description or language.');
        }

        if (!self::isHttpsUrl($notifyUrl) || !self::isHttpsUrl($returnUrl)) {
            throw new InvalidArgumentException('Callback URLs must be absolute HTTPS URLs.');
        }

        $response = $this->post('/payment/card/start', [
            'config' => [
                'language' => $language,
                'notifyUrl' => $notifyUrl,
                'redirectUrl' => $returnUrl,
            ],
            'order' => [
                'amount' => $amountMinor / 100,
                'billing' => $billing,
                'currency' => $currency,
                'dateTime' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeInterface::ATOM),
                'description' => $description,
                'orderID' => $orderId,
                'posSignature' => $this->posSignature,
            ],
            'payment' => ['instrument' => ['type' => 'card']],
        ], isStart: true);

        $payment = $response['payment'] ?? null;
        $transactionId = is_array($payment)
            ? ($payment['ntpID'] ?? null)
            : null;
        $url = is_array($payment)
            ? ($payment['paymentURL'] ?? null)
            : null;
        $code = self::providerCode($response);
        if (
            !is_string($transactionId) || !self::isReference($transactionId)
            || !is_string($url) || !self::isHostedUrl($url)
            || !in_array($code, [null, '0', '00', '101'], true)
        ) {
            throw new NetopiaException('NETOPIA did not return a usable hosted payment.', true, providerCode: $code);
        }

        return new HostedPayment($transactionId, $url);
    }

    public function getStatus(string $orderId, string $transactionId): PaymentStatus
    {
        if (!self::isReference($orderId) || !self::isReference($transactionId)) {
            throw new InvalidArgumentException('Invalid payment references.');
        }

        $response = $this->post('/operation/status', [
            'ntpID' => $transactionId,
            'orderID' => $orderId,
            'posID' => $this->posSignature,
        ]);
        try {
            $status = self::readStatus($response);
        } catch (UnexpectedValueException) {
            throw new NetopiaException('NETOPIA did not return a usable payment status.');
        }

        if ($status->orderId !== $orderId || $status->transactionId !== $transactionId) {
            throw new NetopiaException('NETOPIA returned a different payment reference.');
        }

        return $status;
    }

    public function verifyNotification(
        #[SensitiveParameter] string $rawBody,
        #[SensitiveParameter] string $verificationToken,
    ): PaymentStatus {
        try {
            $claims = JWT::decode($verificationToken, $this->notificationKey);
        } catch (DomainException | UnexpectedValueException) {
            throw new InvalidNotification('NETOPIA notification token could not be verified.');
        }

        $audience = $claims->aud ?? null;
        $subject = $claims->sub ?? null;
        $validAudience = $audience === $this->posSignature
            || (is_array($audience) && in_array($this->posSignature, $audience, true));

        if (
            ($claims->iss ?? null) !== 'NETOPIA Payments' || !$validAudience || !is_string($subject)
            || !hash_equals(base64_encode(hash('sha512', $rawBody, true)), $subject)
        ) {
            throw new InvalidNotification('NETOPIA notification claims do not match this payment endpoint.');
        }

        try {
            return self::readStatus(self::decode($rawBody));
        } catch (JsonException | UnexpectedValueException) {
            throw new InvalidNotification('Invalid NETOPIA notification payload.');
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<array-key, mixed>
     */
    private function post(string $path, #[SensitiveParameter] array $payload, bool $isStart = false): array
    {
        try {
            $json = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('The payment request cannot be encoded as JSON.');
        }

        $request = $this->requests->createRequest('POST', $this->environment->value . $path)
            ->withHeader('Authorization', $this->apiKey)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json')
            ->withBody($this->streams->createStream($json));

        try {
            $response = $this->http->sendRequest($request);
            $status = $response->getStatusCode();
            $body = $response->getBody()->getContents();
        } catch (ClientExceptionInterface | RuntimeException) {
            throw new NetopiaException('Cannot read the NETOPIA response.', $isStart);
        }

        try {
            $decoded = self::decode($body);
        } catch (JsonException | UnexpectedValueException) {
            throw new NetopiaException('NETOPIA returned an invalid response.', $isStart, $status);
        }

        if ($status !== 200) {
            $uncertain = $isStart && !in_array($status, [401, 403], true);

            throw new NetopiaException(
                'NETOPIA did not accept the request.',
                $uncertain,
                $status,
                self::providerCode($decoded),
            );
        }

        return $decoded;
    }

    /** @param array<array-key, mixed> $response */
    private static function readStatus(array $response): PaymentStatus
    {
        $payment = $response['payment'] ?? null;
        $order = $response['order'] ?? null;
        $orderId = is_array($order)
            ? ($order['orderID'] ?? null)
            : null;
        if (!is_array($payment) || !is_string($orderId) || !self::isReference($orderId)) {
            throw new UnexpectedValueException();
        }

        $transactionId = $payment['ntpID'] ?? null;
        $status = $payment['status'] ?? null;
        $amount = $payment['amount'] ?? null;
        $currency = $payment['currency'] ?? null;

        if (
            !is_string($transactionId) || !self::isReference($transactionId) || !is_int($status) || $status < 0
            || !is_string($currency) || !self::isCurrency($currency)
            || (!is_int($amount) && !is_float($amount)) || !is_finite($amount)
            || $amount <= 0 || $amount > self::MAX_AMOUNT_MINOR / 100
        ) {
            throw new UnexpectedValueException();
        }

        $amountMinor = (int) round($amount * 100);
        if (!self::isAmount($amountMinor) || (float) ($amountMinor / 100) !== (float) $amount) {
            throw new UnexpectedValueException();
        }

        return new PaymentStatus($orderId, $transactionId, $amountMinor, $currency, $status);
    }

    /** @return array<array-key, mixed> */
    private static function decode(#[SensitiveParameter] string $body): array
    {
        $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($data) || array_is_list($data)) {
            throw new UnexpectedValueException();
        }

        return $data;
    }

    /** @param array<array-key, mixed> $response */
    private static function providerCode(array $response): ?string
    {
        $error = $response['error'] ?? null;
        $code = is_array($error)
            ? ($error['code'] ?? null)
            : null;
        if (is_int($code)) {
            $code = (string) $code;
        }

        return is_string($code) && preg_match('/\A[0-9]{1,8}\z/', $code) === 1
            ? $code
            : null;
    }

    private static function isReference(string $reference): bool
    {
        return $reference !== '' && $reference === trim($reference) && preg_match(
            '/[\x00-\x1f\x7f]/',
            $reference,
        ) === 0;
    }

    private static function isAmount(int $amountMinor): bool
    {
        return $amountMinor > 0 && $amountMinor <= self::MAX_AMOUNT_MINOR;
    }

    private static function isCurrency(string $currency): bool
    {
        return $currency === 'RON' || $currency === 'EUR';
    }

    private static function isHttpsUrl(string $url): bool
    {
        $parts = parse_url($url);

        return filter_var($url, FILTER_VALIDATE_URL) !== false && is_array($parts)
            && ($parts['scheme'] ?? null) === 'https' && isset($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass']);
    }

    private static function isHostedUrl(string $url): bool
    {
        return self::isHttpsUrl($url)
            && preg_match(
                '/\A(?:[a-z0-9-]+\.)*(?:netopia-payments\.com|mobilpay\.ro)\z/i',
                (string) parse_url($url, PHP_URL_HOST),
            ) === 1
            && in_array(parse_url($url, PHP_URL_PORT), [null, 443], true);
    }
}
