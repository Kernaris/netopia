<?php

declare(strict_types=1);

namespace Kernaris\Netopia;

final readonly class HostedPayment
{
    public function __construct(public string $transactionId, public string $url)
    {
    }
}
