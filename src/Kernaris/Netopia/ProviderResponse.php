<?php

declare(strict_types=1);

namespace Kernaris\Netopia;

use stdClass;
use UnexpectedValueException;

use function in_array;
use function is_float;
use function is_int;
use function is_string;
use function json_decode;
use function parse_url;
use function preg_match;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_PORT;

/** @internal */
final readonly class ProviderResponse
{
    private stdClass $body;

    public function __construct(string $body)
    {
        $data = json_decode($body, flags: JSON_THROW_ON_ERROR);
        if (!$data instanceof stdClass) {
            throw new UnexpectedValueException('Invalid NETOPIA JSON object.');
        }

        $this->body = $data;
    }

    public function hostedPayment(): HostedPayment
    {
        $code = $this->code();
        if (!in_array($code, [null, '0', '00', '101'], true)) {
            throw new NetopiaException('NETOPIA did not return a usable hosted payment.', false, providerCode: $code);
        }

        try {
            $payment = $this->payment();

            return new HostedPayment(self::reference($payment, 'ntpID'), self::hostedUrl($payment));
        } catch (UnexpectedValueException) {
            throw new NetopiaException('NETOPIA did not return a usable hosted payment.', false, providerCode: $code);
        }
    }

    public function status(): PaymentStatus
    {
        $payment = $this->payment();
        $status = $payment->status ?? null;
        $currency = $payment->currency ?? null;
        $amount = new PaymentAmount();
        if (!is_int($status) || $status < 0 || !is_string($currency) || !$amount->supportsCurrency($currency)) {
            throw new UnexpectedValueException('Invalid NETOPIA status or currency.');
        }

        return new PaymentStatus(
            $this->orderReference(),
            self::reference($payment, 'ntpID'),
            $amount->toMinorUnits(self::readAmount($payment)),
            $currency,
            $status,
        );
    }

    public function code(): ?string
    {
        $error = $this->body->error ?? null;
        if (!$error instanceof stdClass) {
            return null;
        }

        if (!is_int($error->code ?? null) && !is_string($error->code ?? null)) {
            return null;
        }

        $code = (string) $error->code;

        return preg_match('/\A[0-9]{1,8}\z/', $code) === 1
            ? $code
            : null;
    }

    private function payment(): stdClass
    {
        $payment = $this->body->payment ?? null;
        if (!$payment instanceof stdClass) {
            throw new UnexpectedValueException('Missing NETOPIA payment.');
        }

        return $payment;
    }

    private function orderReference(): string
    {
        $order = $this->body->order ?? null;
        if (!$order instanceof stdClass) {
            throw new UnexpectedValueException('Missing NETOPIA order.');
        }

        return self::reference($order, 'orderID');
    }

    private static function reference(stdClass $record, string $field): string
    {
        $value = $record->{$field} ?? null;
        if (!is_string($value) || !(new ContactFields())->isReference($value)) {
            throw new UnexpectedValueException('Invalid NETOPIA reference.');
        }

        return $value;
    }

    private static function readAmount(stdClass $payment): int | float
    {
        $amount = $payment->amount ?? null;
        if (!is_int($amount) && !is_float($amount)) {
            throw new UnexpectedValueException('Invalid NETOPIA amount.');
        }

        return $amount;
    }

    private static function hostedUrl(stdClass $payment): string
    {
        $url = $payment->paymentURL ?? null;
        if (!is_string($url) || !(new ContactFields())->isHttpsUrl($url)) {
            throw new UnexpectedValueException('Invalid NETOPIA checkout URL.');
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (
            !is_string($host)
            || preg_match('/\A(?:[a-z0-9-]+\.)*(?:netopia-payments\.com|mobilpay\.ro)\z/i', $host) !== 1
            || !in_array(parse_url($url, PHP_URL_PORT), [null, 443], true)
        ) {
            throw new UnexpectedValueException('Untrusted NETOPIA checkout host.');
        }

        return $url;
    }
}
