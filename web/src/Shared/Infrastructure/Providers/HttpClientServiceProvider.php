<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Providers;

use Application;
use Psr\Http\Client\ClientInterface;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Shared\Infrastructure\Http\GuardedHttpClient;
use Shared\Infrastructure\ServiceProviderInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class HttpClientServiceProvider implements ServiceProviderInterface
{
    /** Seconds without a byte received before an outbound call is abandoned (C2-23). */
    public const DEFAULT_IDLE_TIMEOUT = 120;

    /** Seconds an outbound call may last in all, streaming included (C2-23). */
    public const DEFAULT_MAX_DURATION = 600;

    /**
     * @inheritDoc
     */
    public function register(Application $app): void
    {
        $nativeClient = HttpClient::create();
        $psrClient = new Psr18Client($nativeClient);

        $app
            ->set(HttpClientInterface::class, $nativeClient)
            ->set(ClientInterface::class, $psrClient->withOptions($this->clientOptions()));

        // For URLs a user supplied. Refuses private and reserved addresses
        // and re-checks every redirect.
        $app->set(GuardedClientInterface::class, GuardedHttpClient::class);
    }

    /**
     * The options of every outbound call to a provider. A silent provider
     * used to hold a process for 600 seconds; the idle timeout is now two
     * minutes. The total wall-clock ceiling stays: without it a server that
     * trickles a byte every few minutes holds the request open forever, and
     * provider synchronization runs inside library reads
     * (ReadItemRequestHandler), so that hang lands on a user waiting for a
     * page, not on a background job.
     *
     * @return array<string, mixed>
     */
    public function clientOptions(): array
    {
        return [
            'timeout' => self::seconds('OUTBOUND_HTTP_IDLE_TIMEOUT', self::DEFAULT_IDLE_TIMEOUT),
            'max_duration' => self::seconds('OUTBOUND_HTTP_MAX_DURATION', self::DEFAULT_MAX_DURATION),
            // Authenticated provider requests must never forward custom
            // secret headers through an automatic redirect.
            'max_redirects' => 0,
        ];
    }

    private static function seconds(string $variable, int $default): int
    {
        $value = trim((string) env($variable, ''));

        return ctype_digit($value) && (int) $value > 0 ? (int) $value : $default;
    }
}
