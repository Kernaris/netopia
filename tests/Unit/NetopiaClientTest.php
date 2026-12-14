<?php

declare(strict_types=1);

namespace Kernaris\Netopia\Tests\Unit;

use Firebase\JWT\JWT;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use Kernaris\Netopia\BillingAddress;
use Kernaris\Netopia\Environment;
use Kernaris\Netopia\HostedPayment;
use Kernaris\Netopia\InvalidNotification;
use Kernaris\Netopia\NetopiaClient;
use Kernaris\Netopia\NetopiaException;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

use function base64_encode;
use function hash;
use function json_encode;
use function openssl_pkey_get_details;
use function openssl_pkey_new;
use function time;

use const JSON_THROW_ON_ERROR;
use const OPENSSL_KEYTYPE_RSA;

final class NetopiaClientTest extends TestCase
{
    private static OpenSSLAsymmetricKey $privateKey;

    private static string $publicKey;

    public function testStartsHostedCheckoutWithNoCardFields(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())->method('sendRequest')->with(self::callback(
            static function (RequestInterface $request): bool {
                self::assertSame('POST', $request->getMethod());
                self::assertSame(
                    'https://secure.sandbox.netopia-payments.com/payment/card/start',
                    (string) $request->getUri(),
                );
                self::assertSame('synthetic-api-key', $request->getHeaderLine('Authorization'));
                self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
                self::assertStringContainsString(
                    '"payment":{"instrument":{"type":"card"}}',
                    (string) $request->getBody(),
                );
                self::assertStringContainsString('"amount":12.34', (string) $request->getBody());
                self::assertStringContainsString('"currency":"RON"', (string) $request->getBody());
                self::assertStringContainsString(
                    '"notifyUrl":"https:\\/\\/example.test\\/notify"',
                    (string) $request->getBody(),
                );

                return true;
            },
        ))->willReturn(new Response(
            200,
            [],
            '{"error":{"code":"101"},"payment":{"ntpID":"transaction-1",'
            . '"paymentURL":"https://secure.sandbox.netopia-payments.com/payment/transaction-1"}}',
        ));

        $payment = self::start($this->client($http));

        self::assertSame('transaction-1', $payment->transactionId);
        self::assertSame('https://secure.sandbox.netopia-payments.com/payment/transaction-1', $payment->url);
    }

    public function testStartsOnlyOnceWhenNetworkOutcomeIsUnknown(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $failure = new class ('Synthetic timeout') extends RuntimeException implements NetworkExceptionInterface
        {
            public function getRequest(): RequestInterface
            {
                return (new HttpFactory())->createRequest('POST', 'https://example.test');
            }
        };
        $http->expects(self::once())->method('sendRequest')->willThrowException($failure);

        try {
            self::start($this->client($http));
            self::fail('An interrupted start must be reported.');
        } catch (NetopiaException $exception) {
            self::assertTrue($exception->startMayHaveSucceeded);
            self::assertNull($exception->getPrevious());
        }
    }

    public function testRejectsForeignHostedUrl(): void
    {
        $response = new Response(
            200,
            [],
            '{"payment":{"ntpID":"transaction-1","paymentURL":"https://mobilpay.ro.example.test"}}',
        );
        $http = $this->createStub(ClientInterface::class);
        $http->method('sendRequest')->willReturn($response);

        $this->expectException(NetopiaException::class);
        self::start($this->client($http));
    }

    public function testRejectsAnInvalidAmountBeforeSending(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::never())->method('sendRequest');

        $this->expectException(InvalidArgumentException::class);
        self::start($this->client($http), amountMinor: 0);
    }

    public function testReadsLiveStatusWithBothReferences(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())->method('sendRequest')->with(self::callback(
            static function (RequestInterface $request): bool {
                self::assertSame('https://secure.mobilpay.ro/pay/operation/status', (string) $request->getUri());
                self::assertJsonStringEqualsJsonString(
                    '{"posID":"synthetic-pos","ntpID":"transaction-1","orderID":"order-1"}',
                    (string) $request->getBody(),
                );

                return true;
            },
        ))->willReturn(new Response(200, [], self::body(5)));

        $status = $this->client($http, Environment::Live)->getStatus('order-1', 'transaction-1');

        self::assertSame(5, $status->status);
        self::assertTrue($status->matches('order-1', 'transaction-1', 1234, 'RON'));
        self::assertFalse($status->matches('other-order', 'transaction-1', 1234, 'RON'));
        self::assertFalse($status->matches('order-1', 'other-transaction', 1234, 'RON'));
        self::assertFalse($status->matches('order-1', 'transaction-1', 1235, 'RON'));
        self::assertFalse($status->matches('order-1', 'transaction-1', 1234, 'EUR'));
    }

    public function testRejectsStatusForADifferentTransaction(): void
    {
        $http = $this->createStub(ClientInterface::class);
        $http->method('sendRequest')->willReturn(new Response(200, [], self::body(5)));

        $this->expectException(NetopiaException::class);
        $this->client($http)->getStatus('order-1', 'other-transaction');
    }

    public function testLateAndDuplicateNotificationsCanBeReconciledAgainstCurrentStatus(): void
    {
        $http = $this->createStub(ClientInterface::class);
        $http->method('sendRequest')->willReturn(new Response(200, [], self::body(5)));
        $client = $this->client($http);
        $late = self::body(12);
        $lateToken = self::token($late);
        $approved = self::body(3);

        self::assertSame(3, $client->verifyNotification($approved, self::token($approved))->status);
        $lateDelivery = $client->verifyNotification($late, $lateToken);
        $duplicateDelivery = $client->verifyNotification($late, $lateToken);
        self::assertSame(12, $lateDelivery->status);
        self::assertEquals($lateDelivery, $duplicateDelivery);
        self::assertSame(5, $client->getStatus('order-1', 'transaction-1')->status);
    }

    public function testVerifiesPendingNotificationAndPreservesMinorUnits(): void
    {
        $body = self::body(15);
        $status = $this->client()->verifyNotification($body, self::token($body));

        self::assertSame(15, $status->status);
        self::assertTrue($status->matches('order-1', 'transaction-1', 1234, 'RON'));
    }

    #[DataProvider('invalidClaimCases')]
    public function testRejectsInvalidNotificationClaims(string $claim, int|string $value): void
    {
        $body = self::body(5);

        $this->expectException(InvalidNotification::class);
        $this->client()->verifyNotification($body, self::token($body, [$claim => $value]));
    }

    public function testRejectsInvalidSignatureAlgorithm(): void
    {
        $body = self::body(5);
        $token = JWT::encode(['sub' => base64_encode(hash('sha512', $body, true))], self::$privateKey, 'RS256');

        $this->expectException(InvalidNotification::class);
        $this->client()->verifyNotification($body, $token);
    }

    public function testRejectsASignatureFromADifferentKey(): void
    {
        $otherKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::assertNotFalse($otherKey);
        $body = self::body(5);
        $token = JWT::encode([
            'aud' => 'synthetic-pos',
            'iss' => 'NETOPIA Payments',
            'sub' => base64_encode(hash('sha512', $body, true)),
        ], $otherKey, 'RS512');

        $this->expectException(InvalidNotification::class);
        $this->client()->verifyNotification($body, $token);
    }

    public function testRejectsAnAlteredBody(): void
    {
        $body = self::body(5);

        $this->expectException(InvalidNotification::class);
        $this->client()->verifyNotification($body . ' ', self::token($body));
    }

    public function testRejectsFractionalMinorUnitsInASignedBody(): void
    {
        $body = self::body(5, amount: 12.345);

        $this->expectException(InvalidNotification::class);
        $this->client()->verifyNotification($body, self::token($body));
    }

    public static function setUpBeforeClass(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::assertNotFalse($key);
        $details = openssl_pkey_get_details($key);
        self::assertNotFalse($details);
        self::$privateKey = $key;
        $publicKey = $details['key'] ?? null;
        self::assertIsString($publicKey);
        self::$publicKey = $publicKey;
    }

    /** @return iterable<string, array{string, int|string}> */
    public static function invalidClaimCases(): iterable
    {
        yield 'issuer' => ['iss', 'other-provider'];
        yield 'POS' => ['aud', 'other-pos'];
        yield 'body hash' => ['sub', 'different-body'];
        yield 'expiration' => ['exp', time() - 300];
    }

    private function client(
        ?ClientInterface $http = null,
        Environment $environment = Environment::Sandbox,
    ): NetopiaClient {
        $factory = new HttpFactory();

        return new NetopiaClient(
            $http ?? $this->createStub(ClientInterface::class),
            $factory,
            $factory,
            'synthetic-api-key',
            'synthetic-pos',
            self::$publicKey,
            $environment,
        );
    }

    private static function start(NetopiaClient $client, int $amountMinor = 1234): HostedPayment
    {
        return $client->startPayment(
            'order-1',
            $amountMinor,
            'RON',
            'Sample order',
            new BillingAddress(
                'customer@example.test',
                '+15550100101',
                'Sample',
                'Customer',
                'Sample City',
                642,
                'Romania',
                '',
                '',
                '',
            ),
            'https://example.test/notify',
            'https://example.test/return',
        );
    }

    private static function body(int $status, float $amount = 12.34): string
    {
        return json_encode([
            'order' => ['orderID' => 'order-1'],
            'payment' => ['ntpID' => 'transaction-1', 'status' => $status, 'amount' => $amount, 'currency' => 'RON'],
        ], JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $overrides */
    private static function token(string $body, array $overrides = []): string
    {
        return JWT::encode($overrides + [
            'aud' => ['synthetic-pos'],
            'iss' => 'NETOPIA Payments',
            'sub' => base64_encode(hash('sha512', $body, true)),
        ], self::$privateKey, 'RS512');
    }
}
