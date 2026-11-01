<?php

declare(strict_types=1);

namespace Presentation\Validation;

use JsonException;
use Psr\Http\Message\ServerRequestInterface;
use stdClass;
use UnexpectedValueException;

final class StandardWebhook
{
    private const SECRET_PREFIX = 'whsec_';
    private const TOLERANCE = 5 * 60;
    private const MAX_MESSAGE_ID_BYTES = 255;
    private const MAX_SIGNATURE_HEADER_BYTES = 4096;
    private const MAX_SIGNATURES = 16;

    private string $secret;

    public function __construct(?string $secret)
    {
        $secret = trim((string) $secret);
        if (str_starts_with($secret, self::SECRET_PREFIX)) {
            $secret = substr($secret, strlen(self::SECRET_PREFIX));
        }

        $decoded = base64_decode($secret, true);
        if (!is_string($decoded) || strlen($decoded) < 16) {
            throw new UnexpectedValueException(
                'Webhook verification is not configured.',
            );
        }

        $this->secret = $decoded;
    }

    public function prevalidateHeaders(
        ServerRequestInterface $request,
        ?int $now = null,
    ): void {
        $this->validatedHeaders($request, $now);
    }

    public function verify(
        ServerRequestInterface $request,
        string $payload,
        ?int $now = null,
    ): stdClass {
        [$messageId, $timestamp, $signatureHeader] =
            $this->validatedHeaders($request, $now);

        $this->assertSignature(
            $messageId,
            $timestamp,
            $payload,
            $signatureHeader,
        );

        return $this->decodePayload($payload);
    }

    private function assertSignature(
        string $messageId,
        string $timestamp,
        string $payload,
        string $signatureHeader,
    ): void {
        $expected = hash_hmac(
            'sha256',
            $messageId . '.' . $timestamp . '.' . $payload,
            $this->secret,
            true,
        );

        $matched = false;
        foreach ($this->signatures($signatureHeader) as $signature) {
            $matched = $this->signatureMatches($expected, $signature)
                || $matched;
        }

        if (!$matched) {
            throw new UnexpectedValueException('Invalid webhook signature.');
        }
    }

    /** @return list<string> */
    private function signatures(string $header): array
    {
        $signatures = preg_split('/\s+/', trim($header)) ?: [];
        if ($signatures === [] || count($signatures) > self::MAX_SIGNATURES) {
            throw new UnexpectedValueException('Invalid webhook signature.');
        }

        return $signatures;
    }

    private function signatureMatches(string $expected, string $signature): bool
    {
        $parts = explode(',', $signature, 2);
        if (count($parts) !== 2 || $parts[0] !== 'v1') {
            return false;
        }

        $provided = base64_decode($parts[1], true);
        if (!is_string($provided) || strlen($provided) !== strlen($expected)) {
            return false;
        }

        return hash_equals($expected, $provided);
    }

    private function decodePayload(string $payload): stdClass
    {
        try {
            $decoded = json_decode($payload, false, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new UnexpectedValueException(
                'Invalid webhook payload.',
                previous: $error,
            );
        }
        if (!$decoded instanceof stdClass) {
            throw new UnexpectedValueException('Invalid webhook payload.');
        }

        return $decoded;
    }

    /** @return array{string,string,string} */
    private function validatedHeaders(
        ServerRequestInterface $request,
        ?int $now = null,
    ): array {
        $this->assertRequiredHeaders($request);

        $messageId = $this->validatedMessageId($request);
        $timestamp = $this->validatedTimestamp($request, $now ?? time());
        $signature = $this->validatedSignature($request);

        return [$messageId, $timestamp, $signature];
    }

    private function assertRequiredHeaders(
        ServerRequestInterface $request,
    ): void {
        foreach (['webhook-id', 'webhook-timestamp', 'webhook-signature'] as $name) {
            if ($request->hasHeader($name)) {
                continue;
            }

            throw new UnexpectedValueException(
                "Missing required {$name} header.",
            );
        }
    }

    private function validatedMessageId(
        ServerRequestInterface $request,
    ): string {
        $messageId = trim($request->getHeaderLine('webhook-id'));
        if (
            $messageId === ''
            || strlen($messageId) > self::MAX_MESSAGE_ID_BYTES
            || preg_match('/[\x00-\x20\x7F]/', $messageId) === 1
        ) {
            throw new UnexpectedValueException('Invalid webhook message id.');
        }

        return $messageId;
    }

    private function validatedTimestamp(
        ServerRequestInterface $request,
        int $now,
    ): string {
        $timestamp = trim($request->getHeaderLine('webhook-timestamp'));
        if (
            $timestamp === ''
            || strlen($timestamp) > 12
            || !ctype_digit($timestamp)
        ) {
            throw new UnexpectedValueException('Invalid webhook timestamp.');
        }

        $timestampValue = filter_var($timestamp, FILTER_VALIDATE_INT);
        if (
            !is_int($timestampValue)
            || $timestampValue < $now - self::TOLERANCE
            || $timestampValue > $now + self::TOLERANCE
        ) {
            throw new UnexpectedValueException('Invalid webhook timestamp.');
        }

        return $timestamp;
    }

    private function validatedSignature(
        ServerRequestInterface $request,
    ): string {
        $signature = trim($request->getHeaderLine('webhook-signature'));
        if (
            $signature === ''
            || strlen($signature) > self::MAX_SIGNATURE_HEADER_BYTES
            || preg_match('/[\x00-\x1F\x7F]/', $signature) === 1
        ) {
            throw new UnexpectedValueException('Invalid webhook signature.');
        }

        return $signature;
    }
}
