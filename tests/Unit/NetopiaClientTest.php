<?php

declare(strict_types=1);

namespace Tests\Unit;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use Kernaris\Netopia\BillingAddress;
use Kernaris\Netopia\Environment;
use Kernaris\Netopia\HostedPayment;
use Kernaris\Netopia\NetopiaClient;
use Kernaris\Netopia\NetopiaException;
use Override;
use PHPUnit\Framework\Attributes\CoversNamespace;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

#[CoversNamespace('Kernaris\Netopia')]
final class NetopiaClientTest extends NetopiaTestCase
{
    public function testStartsHostedCheckoutWithNoCardFields(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())->method('sendRequest')->with(
            self::callback(self::matchesHostedRequest(...)),
        )->willReturn(
            new Response(
                200,
                [],
                '{"error":{"code":"101"},"payment":{"ntpID":"transaction-1",'
                . '"paymentURL":"https://secure.sandbox.netopia-payments.com/payment/transaction-1"}}',
            ),
        );

        $payment = self::start($this->client($http));

        self::assertSame('transaction-1', $payment->transactionId);
        self::assertSame('https://secure.sandbox.netopia-payments.com/payment/transaction-1', $payment->url);
    }

    public function testStartsOnlyOnceWhenNetworkOutcomeIsUnknown(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $failure = new class ('Synthetic timeout') extends RuntimeException implements NetworkExceptionInterface
        {
            #[Override]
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
        $http = self::createStub(ClientInterface::class);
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
        $http = self::createStub(ClientInterface::class);
        $http->method('sendRequest')->willReturn(new Response(200, [], self::body(5)));

        $this->expectException(NetopiaException::class);
        $this->client($http)->getStatus('order-1', 'other-transaction');
    }

    private static function matchesHostedRequest(RequestInterface $request): bool
    {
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
}
