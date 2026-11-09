<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Voice;

use Ai\Application\Voice\Speech;
use Ai\Application\Voice\VoiceSynthesizer;
use Ai\Application\Voice\VoiceUnavailable;
use Easy\Container\Attributes\Inject;
use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Throwable;

/**
 * Piper, the local voice (brief: at least one option that stays on the
 * platform): its HTTP server, at the address the administrator gives, in the
 * private network of the platform. No key, nothing leaves.
 */
final class PiperVoice implements VoiceSynthesizer
{
    public const VOICE = 'fr_FR-siwis-medium';

    public function __construct(
        private ClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        #[Inject('option.piper.url')]
        private ?string $url = null,
    ) {
    }

    public function key(): string
    {
        return 'piper';
    }

    public function name(): string
    {
        return 'Piper';
    }

    public function isConfigured(): bool
    {
        return preg_match('#\Ahttps?://#', trim((string) $this->url)) === 1;
    }

    public function voices(): array
    {
        return [['id' => self::VOICE, 'label' => 'Siwis (français)']];
    }

    public function defaultVoice(): string
    {
        return self::VOICE;
    }

    /** Piper runs here: no call is paid. */
    public function costMicroUsd(string $text, Speech $speech): int
    {
        return 0;
    }

    public function synthesize(string $text, ?string $voice = null): Speech
    {
        if (!$this->isConfigured()) {
            throw new VoiceUnavailable("L'adresse de Piper n'est pas réglée.");
        }
        try {
            $response = $this->http->sendRequest(
                $this->requests->createRequest('POST', rtrim(trim((string) $this->url), '/') . '/')
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody($this->streams->createStream(json_encode(['text' => $text], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))),
            );
        } catch (Throwable $e) {
            throw new VoiceUnavailable('Piper injoignable.', previous: $e);
        }
        if ($response->getStatusCode() !== 200) {
            throw new VoiceUnavailable('Piper a répondu ' . $response->getStatusCode() . '.');
        }
        try {
            return Speech::fromWav((string) $response->getBody());
        } catch (InvalidArgumentException $e) {
            throw new VoiceUnavailable("Piper n'a pas rendu de son lisible.", previous: $e);
        }
    }
}
