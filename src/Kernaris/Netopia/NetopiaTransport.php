<?php

declare(strict_types=1);

namespace Kernaris\Netopia;

use InvalidArgumentException;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;
use SensitiveParameter;
use UnexpectedValueException;

use function json_encode;
use function preg_match;

use const JSON_THROW_ON_ERROR;

/** @internal */
final readonly class NetopiaTransport
{
    public function __construct(
        private ClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        #[SensitiveParameter] private string $apiKey,
        private Environment $environment,
    ) {
        if ($apiKey === '' || preg_match('/[\x00-\x20\x7f]/', $apiKey) !== 0) {
            throw new InvalidArgumentException('Invalid NETOPIA API key.');
        }
    }

    public function post(string $path, #[SensitiveParameter] object $payload): ProviderResponse
    {
        $request = $this->requests->createRequest('POST', $this->environment->value . $path)
            ->withHeader('Authorization', $this->apiKey)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json')
            ->withBody($this->streams->createStream(self::encode($payload)));

        try {
            $response = $this->http->sendRequest($request);
            $status = $response->getStatusCode();
            $body = $response->getBody()->getContents();
        } catch (ClientExceptionInterface | RuntimeException) {
            throw new NetopiaException('Cannot read the NETOPIA response.', false);
        }

        return self::readResponse($body, $status);
    }

    private static function encode(#[SensitiveParameter] object $payload): string
    {
        try {
            return json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('The payment request cannot be encoded as JSON.');
        }
    }

    private static function readResponse(#[SensitiveParameter] string $body, int $status,): ProviderResponse
    {
        try {
            $decoded = new ProviderResponse($body);
        } catch (JsonException | UnexpectedValueException) {
            throw new NetopiaException('NETOPIA returned an invalid response.', false, $status);
        }

        if ($status !== 200) {
            throw new NetopiaException('NETOPIA did not accept the request.', false, $status, $decoded->code());
        }

        return $decoded;
    }
}
