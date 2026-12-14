<?php

declare(strict_types=1);

namespace Kernaris\Netopia;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use SensitiveParameter;

use function preg_match;
use function trim;

/** @internal */
final readonly class PaymentRequests
{
    private ContactFields $fields;

    private PaymentAmount $amount;

    public function __construct(private string $posSignature)
    {
        $this->fields = new ContactFields();
        $this->amount = new PaymentAmount();
    }

    public function hosted(
        string $orderId,
        int $amountMinor,
        string $currency,
        string $description,
        #[SensitiveParameter] BillingAddress $billing,
        string $notifyUrl,
        string $returnUrl,
        string $language,
    ): object {
        return (object) [
            'config' => $this->callbacks($notifyUrl, $returnUrl, $language),
            'order' => $this->order($orderId, $amountMinor, $currency, $description, $billing),
            'payment' => ['instrument' => ['type' => 'card']],
        ];
    }

    public function status(string $orderId, string $transactionId): object
    {
        if (!$this->fields->isReference($orderId) || !$this->fields->isReference($transactionId)) {
            throw new InvalidArgumentException('Invalid payment references.');
        }

        return (object) [
            'ntpID' => $transactionId,
            'orderID' => $orderId,
            'posID' => $this->posSignature,
        ];
    }

    /** @return array<string, \Kernaris\Netopia\BillingAddress|float|string> */
    private function order(
        string $orderId,
        int $amountMinor,
        string $currency,
        string $description,
        #[SensitiveParameter] BillingAddress $billing,
    ): array {
        if (
            !$this->fields->isReference($orderId)
            || !$this->amount->isValid($amountMinor)
            || !$this->amount->supportsCurrency($currency)
        ) {
            throw new InvalidArgumentException('Invalid order reference, amount or currency.');
        }

        if (trim($description) === '') {
            throw new InvalidArgumentException('Invalid payment description.');
        }

        return [
            'amount' => (float) ($amountMinor / 100),
            'billing' => $billing,
            'currency' => $currency,
            'dateTime' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeInterface::ATOM),
            'description' => $description,
            'orderID' => $orderId,
            'posSignature' => $this->posSignature,
        ];
    }

    /** @return array<string, string> */
    private function callbacks(string $notifyUrl, string $returnUrl, string $language): array
    {
        if (!$this->fields->isHttpsUrl($notifyUrl) || !$this->fields->isHttpsUrl($returnUrl)) {
            throw new InvalidArgumentException('Callback URLs must be absolute HTTPS URLs.');
        }

        if (preg_match('/\A[a-z]{2}\z/', $language) !== 1) {
            throw new InvalidArgumentException('Invalid payment language.');
        }

        return [
            'language' => $language,
            'notifyUrl' => $notifyUrl,
            'redirectUrl' => $returnUrl,
        ];
    }
}
