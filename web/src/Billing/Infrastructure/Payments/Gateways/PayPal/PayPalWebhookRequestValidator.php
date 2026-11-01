<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Payments\Gateways\PayPal;

use Easy\Http\Message\StatusCode;
use JsonException;
use Presentation\Exceptions\HttpException;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Validates the bounded payload and PayPal signature before domain dispatch.
 */
final class PayPalWebhookRequestValidator
{
    private const MAX_PAYLOAD_BYTES = 1_048_576;

    public function __construct(
        private Client $client,
        private ?string $webhookId,
        private ?string $errorMessage,
    ) {
    }

    public function validate(ServerRequestInterface $request): object
    {
        $this->assertConfigured();
        $this->assertRequiredHeaders($request);
        $this->assertContentLength($request);
        [$event, $webhookEvent] = $this->decodePayload(
            $this->readBoundedPayload($request)
        );
        $this->verifySignature($request, $webhookEvent);

        return $event;
    }

    private function assertConfigured(): void
    {
        if ($this->errorMessage !== null) {
            throw new HttpException(
                $this->errorMessage,
                StatusCode::BAD_REQUEST
            );
        }

        if (!$this->webhookId) {
            throw new HttpException(
                'Missing PayPal webhook id',
                StatusCode::INTERNAL_SERVER_ERROR
            );
        }
    }

    private function assertRequiredHeaders(
        ServerRequestInterface $request
    ): void {
        $headers = [
            'PAYPAL-AUTH-ALGO',
            'PAYPAL-CERT-URL',
            'PAYPAL-TRANSMISSION-ID',
            'PAYPAL-TRANSMISSION-TIME',
        ];

        foreach ($headers as $header) {
            if (!$request->hasHeader($header)) {
                throw new HttpException(
                    "Missing {$header} header",
                    StatusCode::BAD_REQUEST
                );
            }
        }
    }

    private function assertContentLength(ServerRequestInterface $request): void
    {
        $contentLength = $request->getHeaderLine('Content-Length');
        if (
            $contentLength !== ''
            && (
                !ctype_digit($contentLength)
                || (int) $contentLength > self::MAX_PAYLOAD_BYTES
            )
        ) {
            throw new HttpException(
                'PayPal webhook payload is too large',
                StatusCode::PAYLOAD_TOO_LARGE,
            );
        }
    }

    /** @return array{0:object,1:array<string,mixed>} */
    private function decodePayload(string $payload): array
    {
        try {
            $event = json_decode(
                $payload,
                false,
                32,
                JSON_THROW_ON_ERROR,
            );
            $webhookEvent = json_decode(
                $payload,
                true,
                32,
                JSON_THROW_ON_ERROR,
            );
        } catch (JsonException $exception) {
            throw new HttpException(
                'Invalid PayPal webhook payload',
                StatusCode::BAD_REQUEST,
                previous: $exception,
            );
        }

        if (
            !is_object($event)
            || !$this->hasEventId($event)
            || !is_string($event->event_type ?? null)
            || strlen($event->event_type) > 150
            || !is_object($event->resource ?? null)
            || !is_array($webhookEvent)
        ) {
            throw new HttpException(
                'Invalid PayPal webhook payload',
                StatusCode::BAD_REQUEST,
            );
        }

        /** @var array<string,mixed> $webhookEvent */
        return [$event, $webhookEvent];
    }

    /** The event id is what the replay protection remembers (C2-34): it is required. */
    private function hasEventId(object $event): bool
    {
        $eventId = $event->id ?? null;

        return is_string($eventId) && $eventId !== '' && strlen($eventId) <= 255;
    }

    /** @param array<string,mixed> $webhookEvent */
    private function verifySignature(
        ServerRequestInterface $request,
        array $webhookEvent,
    ): void {
        $response = $this->client->sendRequest(
            'POST',
            '/v1/notifications/verify-webhook-signature',
            [
                'auth_algo' => $request->getHeaderLine('PAYPAL-AUTH-ALGO'),
                'cert_url' => $request->getHeaderLine('PAYPAL-CERT-URL'),
                'transmission_id' => $request->getHeaderLine(
                    'PAYPAL-TRANSMISSION-ID'
                ),
                'transmission_sig' => $request->getHeaderLine(
                    'PAYPAL-TRANSMISSION-SIG'
                ),
                'transmission_time' => $request->getHeaderLine(
                    'PAYPAL-TRANSMISSION-TIME'
                ),
                'webhook_id' => $this->webhookId,
                'webhook_event' => $webhookEvent,
            ]
        );

        if ($response->getStatusCode() !== StatusCode::OK->value) {
            throw new HttpException(
                'Invalid webhook signature',
                StatusCode::BAD_REQUEST
            );
        }

        $body = json_decode($response->getBody()->getContents());
        if (
            !is_object($body)
            || !isset($body->verification_status)
            || $body->verification_status !== 'SUCCESS'
        ) {
            throw new HttpException(
                'Invalid webhook signature',
                StatusCode::BAD_REQUEST
            );
        }
    }

    private function readBoundedPayload(
        ServerRequestInterface $request
    ): string {
        $stream = $request->getBody();
        if (!$stream->isReadable()) {
            throw new HttpException(
                'PayPal webhook payload is unreadable',
                StatusCode::BAD_REQUEST,
            );
        }

        $payload = '';
        while (!$stream->eof()) {
            $remaining = self::MAX_PAYLOAD_BYTES + 1 - strlen($payload);
            if ($remaining <= 0) {
                throw new HttpException(
                    'PayPal webhook payload is too large',
                    StatusCode::PAYLOAD_TOO_LARGE,
                );
            }

            $chunk = $stream->read(min(8192, $remaining));
            if ($chunk === '') {
                throw new HttpException(
                    'PayPal webhook payload is unreadable',
                    StatusCode::BAD_REQUEST,
                );
            }
            $payload .= $chunk;
        }

        if (strlen($payload) > self::MAX_PAYLOAD_BYTES) {
            throw new HttpException(
                'PayPal webhook payload is too large',
                StatusCode::PAYLOAD_TOO_LARGE,
            );
        }

        return $payload;
    }
}
