<?php

declare(strict_types=1);

namespace Kernaris\Netopia;

use InvalidArgumentException;

use function array_map;
use function filter_var;
use function in_array;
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
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || $country < 1 || $country > 999) {
            throw new InvalidArgumentException('Invalid NETOPIA billing address.');
        }

        $required = [$phone, $firstName, $lastName, $city, $countryName];
        if (in_array('', array_map(trim(...), $required), true)) {
            throw new InvalidArgumentException('Invalid NETOPIA billing address.');
        }
    }
}
