<?php

declare(strict_types=1);

namespace Kernaris\Netopia;

use RuntimeException;

final class NetopiaException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $startMayHaveSucceeded = false,
        public readonly ?int $httpStatus = null,
        public readonly ?string $providerCode = null,
    ) {
        parent::__construct($message);
    }
}
