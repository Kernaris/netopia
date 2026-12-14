<?php

declare(strict_types=1);

namespace Kernaris\Netopia;

final readonly class PaymentStatus
{
    public function __construct(
        public string $orderId,
        public string $transactionId,
        public int $amountMinor,
        public string $currency,
        public int $status,
    ) {
    }

    public function matches(string $orderId, string $transactionId, int $amountMinor, string $currency): bool
    {
        return $this->orderId === $orderId
            && $this->transactionId === $transactionId
            && $this->amountMinor === $amountMinor
            && $this->currency === $currency;
    }
}
