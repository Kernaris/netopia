<?php

declare(strict_types=1);

namespace Kernaris\Netopia;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use SensitiveParameter;
use UnexpectedValueException;

use function in_array;

final readonly class NetopiaClient
{
    private NetopiaTransport $transport;

    private NotificationVerifier $notifications;

    private PaymentRequests $payments;

    public function __construct(
        ClientInterface $http,
        RequestFactoryInterface $requests,
        StreamFactoryInterface $streams,
        #[SensitiveParameter] string $apiKey,
        string $posSignature,
        string $notificationPublicKey,
        Environment $environment = Environment::Sandbox,
    ) {
        $this->transport = new NetopiaTransport($http, $requests, $streams, $apiKey, $environment);
        $this->notifications = new NotificationVerifier($posSignature, $notificationPublicKey);
        $this->payments = new PaymentRequests($posSignature);
    }

    public function startPayment(
        string $orderId,
        int $amountMinor,
        string $currency,
        string $description,
        #[SensitiveParameter] BillingAddress $billing,
        string $notifyUrl,
        string $returnUrl,
        string $language = 'ro',
    ): HostedPayment {
        $payload = $this->payments->hosted(
            $orderId,
            $amountMinor,
            $currency,
            $description,
            $billing,
            $notifyUrl,
            $returnUrl,
            $language,
        );

        try {
            return $this->transport->post('/payment/card/start', $payload)->hostedPayment();
        } catch (NetopiaException $exception) {
            throw new NetopiaException(
                $exception->getMessage(),
                !in_array($exception->httpStatus, [401, 403], true),
                $exception->httpStatus,
                $exception->providerCode,
            );
        }
    }

    public function getStatus(string $orderId, string $transactionId): PaymentStatus
    {
        $payload = $this->payments->status($orderId, $transactionId);
        $response = $this->transport->post('/operation/status', $payload);
        try {
            $status = $response->status();
        } catch (UnexpectedValueException) {
            throw new NetopiaException('NETOPIA did not return a usable payment status.', false);
        }

        if ($status->orderId !== $orderId || $status->transactionId !== $transactionId) {
            throw new NetopiaException('NETOPIA returned a different payment reference.', false);
        }

        return $status;
    }

    public function verifyNotification(
        #[SensitiveParameter] string $rawBody,
        #[SensitiveParameter] string $verificationToken,
    ): PaymentStatus {
        return $this->notifications->verify($rawBody, $verificationToken);
    }
}
