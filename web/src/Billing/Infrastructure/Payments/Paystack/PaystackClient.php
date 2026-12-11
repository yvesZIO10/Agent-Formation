<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Payments\Paystack;

use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\Exceptions\UnknownOutcomeException;
use Easy\Container\Attributes\Inject;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/** The calls to the Paystack API. The test or live mode follows from the key. */
class PaystackClient
{
    public function __construct(
        private ClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        #[Inject('option.paystack.secret_key')]
        private ?string $secretKey = null,
        private string $baseUrl = 'https://api.paystack.co',
    ) {
        // The fake server of the browser tests, never in production.
        $override = (string) env('PAYSTACK_BASE_URL', '');
        if ($override !== '' && strtolower(trim((string) env('ENVIRONMENT', 'prod'))) !== 'prod') {
            $this->baseUrl = $override;
        }
    }

    /** The key of the back office, or else the one of the environment. */
    public function secretKey(): string
    {
        return trim((string) ($this->secretKey ?: env('PAYSTACK_SECRET_KEY', '')));
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array{0:int,1:object} The HTTP status and the decoded answer.
     * @throws UnknownOutcomeException When the outcome is unknown: nothing came back that can be read.
     * @throws PaymentException When Paystack is not configured: nothing was sent.
     */
    public function send(string $method, string $path, ?array $body = null): array
    {
        $key = $this->secretKey();
        if ($key === '') {
            throw new PaymentException('Paystack is not configured');
        }

        $request = $this->requests->createRequest($method, $this->baseUrl . $path)
            ->withHeader('Authorization', 'Bearer ' . $key)
            ->withHeader('Content-Type', 'application/json');

        try {
            if ($body !== null) {
                $request = $request->withBody($this->streams->createStream(json_encode($body, JSON_THROW_ON_ERROR)));
            }

            $response = $this->http->sendRequest($request);
            $decoded = json_decode((string) $response->getBody(), false, 32, JSON_THROW_ON_ERROR);
        } catch (ClientExceptionInterface | JsonException $error) {
            throw new UnknownOutcomeException('Paystack could not be reached', previous: $error);
        }

        if (!is_object($decoded)) {
            throw new UnknownOutcomeException('Invalid answer from Paystack');
        }

        return [$response->getStatusCode(), $decoded];
    }
}
