<?php

declare(strict_types=1);

namespace Kernaris\Netopia;

use DomainException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use InvalidArgumentException;
use JsonException;
use OpenSSLAsymmetricKey;
use SensitiveParameter;
use stdClass;
use UnexpectedValueException;

use function base64_encode;
use function get_object_vars;
use function hash;
use function hash_equals;
use function in_array;
use function is_array;
use function is_string;
use function openssl_pkey_get_details;
use function openssl_pkey_get_public;
use function strlen;

use const OPENSSL_KEYTYPE_RSA;

/** @internal */
final readonly class NotificationVerifier
{
    private Key $key;

    public function __construct(private string $posSignature, string $publicKey)
    {
        if (!(new ContactFields())->isReference($posSignature) || strlen($posSignature) > 64) {
            throw new InvalidArgumentException('Invalid NETOPIA POS signature.');
        }

        $this->key = new Key(self::rsaKey($publicKey), 'RS512');
    }

    public function verify(#[SensitiveParameter] string $body, #[SensitiveParameter] string $token,): PaymentStatus
    {
        $claims = $this->decodeToken($token);
        $this->validateClaims($claims, $body);

        try {
            return (new ProviderResponse($body))->status();
        } catch (JsonException | UnexpectedValueException) {
            throw new InvalidNotification('Invalid NETOPIA notification payload.');
        }
    }

    private function decodeToken(#[SensitiveParameter] string $token): stdClass
    {
        try {
            /** @var callable(string, \Firebase\JWT\Key): \stdClass $decode */
            $decode = [JWT::class, 'decode'];

            return $decode($token, $this->key);
        } catch (DomainException | UnexpectedValueException) {
            throw new InvalidNotification('NETOPIA notification token could not be verified.');
        }
    }

    private function validateClaims(stdClass $claims, #[SensitiveParameter] string $body): void
    {
        if (($claims->iss ?? null) !== 'NETOPIA Payments' || !$this->matchesAudience($claims)) {
            throw new InvalidNotification('NETOPIA notification claims do not match this payment endpoint.');
        }

        $subject = $claims->sub ?? null;
        if (!is_string($subject) || !hash_equals(base64_encode(hash('sha512', $body, true)), $subject)) {
            throw new InvalidNotification('NETOPIA notification body does not match the verification token.');
        }
    }

    private function matchesAudience(stdClass $claims): bool
    {
        $fields = get_object_vars($claims);
        if (!isset($fields['aud'])) {
            return false;
        }

        if (is_array($fields['aud'])) {
            return in_array($this->posSignature, $fields['aud'], true);
        }

        return $fields['aud'] === $this->posSignature;
    }

    private static function rsaKey(string $publicKey): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_get_public($publicKey);
        if ($key === false) {
            throw new InvalidArgumentException('A NETOPIA RSA public key or certificate is required.');
        }

        $details = openssl_pkey_get_details($key);
        if (
            $details === false
            || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA
            || ($details['bits'] ?? 0) < 2048
        ) {
            throw new InvalidArgumentException('A NETOPIA RSA key must be at least 2048 bits.');
        }

        return $key;
    }
}
