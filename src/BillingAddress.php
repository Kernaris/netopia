<?php

declare(strict_types=1);

namespace Kernaris\Netopia;

use InvalidArgumentException;

use function filter_var;
use function trim;

use const FILTER_VALIDATE_EMAIL;

final readonly class BillingAddress
{
    public function __construct(
        public string $email,
        public string $phone,
        public string $firstName,
        public string $lastName,
        public string $city,
        public int $country,
        public string $countryName,
        public string $state,
        public string $postalCode,
        public string $details,
    ) {
        if (
            filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || $country < 1
            || $country > 999
            || trim($phone) === ''
            || trim($firstName) === ''
            || trim($lastName) === ''
            || trim($city) === ''
            || trim($countryName) === ''
        ) {
            throw new InvalidArgumentException('Invalid NETOPIA billing address.');
        }
    }
}
