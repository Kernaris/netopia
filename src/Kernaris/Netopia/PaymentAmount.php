<?php

declare(strict_types=1);

namespace Kernaris\Netopia;

use UnexpectedValueException;

use function is_finite;
use function round;

/** @internal */
final class PaymentAmount
{
    // Keep cent values below the precision limit of the provider's JSON numbers.
    private const int MAX_AMOUNT_MINOR = 9_999_999_999_999;

    public function isValid(int $amountMinor): bool
    {
        return $amountMinor > 0 && $amountMinor <= self::MAX_AMOUNT_MINOR;
    }

    public function supportsCurrency(string $currency): bool
    {
        return $currency === 'RON' || $currency === 'EUR';
    }

    public function toMinorUnits(int | float $amount): int
    {
        if (!is_finite($amount) || $amount <= 0 || $amount > self::MAX_AMOUNT_MINOR / 100) {
            throw new UnexpectedValueException('Invalid provider amount.');
        }

        $amountMinor = (int) round((float) $amount * 100.0);
        if ((float) ($amountMinor / 100) !== (float) $amount) {
            throw new UnexpectedValueException('Provider amount has fractional minor units.');
        }

        return $amountMinor;
    }
}
