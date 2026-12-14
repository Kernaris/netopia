<?php

declare(strict_types=1);

namespace Kernaris\Netopia;

enum Environment: string
{
    case Sandbox = 'https://secure.sandbox.netopia-payments.com';
    case Live = 'https://secure.mobilpay.ro/pay';
}
