# Hosted checkout integration

You need a PSR-18 HTTP client and PSR-17 request and stream factories. If your application already provides them, pass those implementations to `NetopiaClient`. The example below uses Guzzle.

```sh
composer require guzzlehttp/guzzle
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

## Payment methods

The initial release covers hosted card checkout. Wallets, installments and bank payments depend on merchant configuration and provider verification. Refund support is planned after the provider contract is proven.
