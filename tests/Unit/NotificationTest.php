<?php

declare(strict_types=1);

namespace Tests\Unit;

use Firebase\JWT\JWT;
use GuzzleHttp\Psr7\Response;
use Kernaris\Netopia\InvalidNotification;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Client\ClientInterface;

use function base64_encode;
use function hash;
use function openssl_pkey_new;
use function time;

use const OPENSSL_KEYTYPE_RSA;

#[CoversNamespace('Kernaris\Netopia')]
final class NotificationTest extends NetopiaTestCase
{
    public function testLateAndDuplicateNotificationsCanBeReconciledAgainstCurrentStatus(): void
    {
        $http = self::createStub(ClientInterface::class);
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
        $token = self::encode(['sub' => base64_encode(hash('sha512', $body, true))], self::$privateKey, 'RS256');

        $this->expectException(InvalidNotification::class);
        $this->client()->verifyNotification($body, $token);
    }

    public function testRejectsASignatureFromADifferentKey(): void
    {
        $otherKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        if ($otherKey === false) {
            self::fail('Failed to generate a second synthetic RSA key.');
        }

        $body = self::body(5);
        $token = self::encode([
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

    /** @return iterable<string, array{string, int|string}> */
    public static function invalidClaimCases(): iterable
    {
        yield 'issuer' => ['iss', 'other-provider'];
        yield 'POS' => ['aud', 'other-pos'];
        yield 'body hash' => ['sub', 'different-body'];
        yield 'expiration' => ['exp', time() - 300];
    }

    /** @param array<string, int|string> $overrides */
    private static function token(string $body, array $overrides = []): string
    {
        return self::encode($overrides + [
            'aud' => ['synthetic-pos'],
            'iss' => 'NETOPIA Payments',
            'sub' => base64_encode(hash('sha512', $body, true)),
        ], self::$privateKey, 'RS512');
    }

    /** @param array<string, int|string|list<string>> $claims */
    private static function encode(array $claims, OpenSSLAsymmetricKey $key, string $algorithm): string
    {
        /** @var callable(array<string, int|string|list<string>>, \OpenSSLAsymmetricKey, string): string $encode */
        $encode = [JWT::class, 'encode'];

        return $encode($claims, $key, $algorithm);
    }
}
