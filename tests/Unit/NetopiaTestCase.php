<?php

declare(strict_types=1);

namespace Tests\Unit;

use GuzzleHttp\Psr7\HttpFactory;
use Kernaris\Netopia\Environment;
use Kernaris\Netopia\NetopiaClient;
use OpenSSLAsymmetricKey;
use Override;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;

use function json_encode;
use function openssl_pkey_get_details;
use function openssl_pkey_new;

use const JSON_THROW_ON_ERROR;
use const OPENSSL_KEYTYPE_RSA;

abstract class NetopiaTestCase extends TestCase
{
    protected static OpenSSLAsymmetricKey $privateKey;

    private static string $publicKey;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        if ($key === false) {
            self::fail('Failed to generate a synthetic RSA key.');
        }

        $details = openssl_pkey_get_details($key);
        if ($details === false) {
            self::fail('Failed to read the synthetic RSA key.');
        }

        self::$privateKey = $key;
        $publicKey = $details['key'] ?? null;
        self::assertIsString($publicKey);
        self::$publicKey = $publicKey;
    }

    protected function client(
        ?ClientInterface $http = null,
        Environment $environment = Environment::Sandbox,
    ): NetopiaClient {
        $factory = new HttpFactory();

        return new NetopiaClient(
            $http ?? self::createStub(ClientInterface::class),
            $factory,
            $factory,
            'synthetic-api-key',
            'synthetic-pos',
            self::$publicKey,
            $environment,
        );
    }

    protected static function body(int $status, float $amount = 12.34): string
    {
        return json_encode([
            'order' => ['orderID' => 'order-1'],
            'payment' => ['ntpID' => 'transaction-1', 'status' => $status, 'amount' => $amount, 'currency' => 'RON'],
        ], JSON_THROW_ON_ERROR);
    }
}
