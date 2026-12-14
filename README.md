# Kernaris NETOPIA

A PHP 8.4+ Composer library for NETOPIA Payments API v2. Create a hosted checkout, read a payment's status, and verify instant payment notifications (IPNs). NETOPIA hosts the card form and handles 3-D Secure.

The client uses the hosted HTTP API directly and uses PHP-JWT 7.x for notification verification. During the PHP 8.4 evaluation, Composer blocked installation of the official SDK v1.0.6 because its PHP-JWT 6.x dependency was covered by advisory `PKSA-y2cr-5h3j-g3ys`. [NETOPIA SDK requirements](https://packagist.org/packages/netopia/payment2) · [PHP-JWT advisories](https://packagist.org/packages/firebase/php-jwt/advisories)

## Installation

Install the development branch from GitHub. Any PSR-18 client and PSR-17 request and stream factories work. This example uses Guzzle.

```sh
composer config repositories.netopia vcs https://github.com/Kernaris/netopia.git
composer require kernaris/netopia:dev-main guzzlehttp/guzzle:^7.10
```

## Start a hosted payment

Use the merchant POS signature, API key and NETOPIA's RSA notification verification public key or certificate for the selected environment. Supply them from your application's configuration or secret store. The client defaults to sandbox. Pass `Environment::Live` explicitly for live checkout. Configure the HTTP client to verify TLS, use bounded timeouts, and avoid automatic redirects and retries.

```php
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Kernaris\Netopia\BillingAddress;
use Kernaris\Netopia\NetopiaClient;

$factory = new HttpFactory();
$netopia = new NetopiaClient(
    new Client(['connect_timeout' => 5, 'timeout' => 15]),
    $factory,
    $factory,
    $apiKey,
    $posSignature,
    $notificationPublicKey,
);

$hostedPayment = $netopia->startPayment(
    orderId: 'order-123',
    amountMinor: 1234,
    currency: 'RON',
    description: 'Order 123',
    billing: new BillingAddress(
        email: 'customer@example.test',
        phone: '+15550100101',
        firstName: 'Sample',
        lastName: 'Customer',
        city: 'Sample City',
        country: 642,
        countryName: 'Romania',
        state: '',
        postalCode: '',
        details: '',
    ),
    notifyUrl: 'https://merchant.example.test/netopia/notify',
    returnUrl: 'https://merchant.example.test/netopia/return',
);
```

Persist your expected order ID, amount and currency before starting checkout. Pass a positive integer in minor units, such as `1234` for RON 12.34. The package accepts `RON` and `EUR`. Currency availability depends on your merchant POS. Store `$hostedPayment->transactionId` and redirect the customer to `$hostedPayment->url`.

A `NetopiaException` with `startMayHaveSucceeded` set means NETOPIA may have created a payment. Reconcile the original order reference before trying again, using the transaction reference when available or consulting the merchant dashboard. The client sends each start request once.

## Verify and reconcile notifications

Pass the unchanged HTTP body and the `Verification-Token` header to `verifyNotification`. The method throws `InvalidNotification` on a failed check.

```php
$notification = $netopia->verifyNotification($rawBody, $verificationToken);

// Look up the expected order using the verified order ID. Use the values stored by your app.
$order = $orders->find($notification->orderId);
if ($order === null || !$notification->matches(
    $order->id,
    $order->netopiaTransactionId,
    $order->amountMinor,
    $order->currency,
)) {
    // Record a reconciliation mismatch using your application's process.
    return;
}

$current = $netopia->getStatus($order->id, $order->netopiaTransactionId);
if ($current->matches($order->id, $order->netopiaTransactionId, $order->amountMinor, $order->currency)
    && in_array($current->status, [3, 5], true)
) {
    $orders->recordPaymentOnce($order->id, $current->transactionId);
}
```

`$orders` represents the application's storage and fulfillment logic. The library exposes NETOPIA's numeric status. NETOPIA documents `3` as paid, `5` as confirmed, `12` as rejected and `15` as requiring 3-D Secure. Use the authoritative status response to drive order changes. Keep fulfillment idempotent and leave order state pending when read-back is unavailable. The browser return endpoint can display progress while the server reconciles the payment. [NETOPIA API specification](https://secure.sandbox.netopia-payments.com/spec)

Acknowledge supported notifications after your application has persisted them or durably queued reconciliation. NETOPIA's sample acknowledges success with `{"errorType":0,"errorCode":null,"errorMessage":""}`. Keep the token, raw payload and merchant credentials out of application logs. [NETOPIA IPN reference implementation](https://github.com/netopiapayments/composer/blob/v1.0.6/src/IPN.php)

## Development and release

The development checks use the WebServCo component skeleton's scripts and shared rules. Install PHP with the AST extension for Phan and Xdebug for PHPUnit coverage, or use the included DDEV configuration.

```sh
composer install
composer validate --strict
composer check
composer check:skeleton
composer test
```

`composer check` runs Parallel Lint, PHP_CodeSniffer, PHPStan, PHPMD, Psalm, and Phan. The tests use synthetic requests, responses and signing keys. The first release requires an authorized merchant sandbox run for hosted checkout, 3-D Secure, approval, decline, status and IPNs. Wallets, installments and bank payments depend on merchant configuration and provider verification. Refunds are planned after the provider contract is proven.

## Credits

- **Radu Maier and WebServCo** for the [component skeleton](https://github.com/webservco/component-skeleton), [component-common](https://packagist.org/packages/webservco/component-common) and [coding standards](https://packagist.org/packages/webservco/coding-standards). The repository starts from the original component skeleton history.
- **NETOPIA Payments** for the payments service, specification and public SDK used as a reference. [NETOPIA API specification](https://secure.sandbox.netopia-payments.com/spec) · [NETOPIA PHP SDK](https://packagist.org/packages/netopia/payment2)
- **PHP-FIG** for the [PSR-7](https://www.php-fig.org/psr/psr-7/), [PSR-17](https://www.php-fig.org/psr/psr-17/) and [PSR-18](https://www.php-fig.org/psr/psr-18/) interfaces. **Neuman Vong, Anant Narayanan and contributors** for [PHP-JWT](https://packagist.org/packages/firebase/php-jwt).
- **Tooling maintainers and contributors** for [PHP_CodeSniffer](https://github.com/PHPCSStandards/PHP_CodeSniffer), [Slevomat Coding Standard](https://github.com/slevomat/coding-standard), the [Composer installer](https://github.com/PHPCSStandards/composer-installer), [PHPStan](https://github.com/phpstan/phpstan), [PHPUnit](https://github.com/sebastianbergmann/phpunit) and [Guzzle PSR-7](https://github.com/guzzle/psr7).
- **Project layout and analysis tooling** from PDS Skeleton, PHP Parallel Lint, PHPMD, Psalm and Phan. [PDS Skeleton](https://github.com/php-pds/skeleton) · [PHP Parallel Lint](https://github.com/php-parallel-lint/PHP-Parallel-Lint) · [PHPMD](https://github.com/phpmd/phpmd) · [Psalm](https://github.com/vimeo/psalm) · [Phan](https://github.com/phan/phan)

## License

MIT. The license includes the original WebServCo copyright notice. [LICENSE.md](LICENSE.md)
