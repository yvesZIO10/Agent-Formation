<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Easy\Http\Message\StatusCode;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\AiProviderUnreachableException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * A provider that never answered is a different fact from a provider that
 * refused, and the routes used to tell neither: a DNS or TLS failure escaped
 * every catch and surfaced as an unhandled 500. Production logs showed it as
 * `Unhandled request exception` on POST /api/ai/images while the developer's
 * machine simply could not reach queue.fal.run.
 */
final class AiProviderUnreachableTest extends TestCase
{
    private const HANDLERS = [
        'CompositionsApi',
        'FalAiKlingVoiceApi',
        'ImagesApi',
        'SpeechesApi',
        'VideoApi',
        'VoiceIsolationApi',
    ];

    public function testTransportFailuresAreCaughtByTheDeclaredClause(): void
    {
        // The clause catches ClientExceptionInterface; Symfony raises the
        // network subtype. This is the link the routes depend on.
        self::assertTrue(
            is_subclass_of(
                NetworkExceptionInterface::class,
                ClientExceptionInterface::class,
            ),
        );

        $failure = $this->networkFailure();
        self::assertInstanceOf(ClientExceptionInterface::class, $failure);
    }

    public function testAnUnreachableProviderIsNotReportedAsABadRequest(): void
    {
        $exception = new AiProviderUnreachableException($this->networkFailure());

        // 503, not 422: nothing is wrong with what the user asked for.
        self::assertSame(StatusCode::SERVICE_UNAVAILABLE, $exception->statusCode);
        self::assertSame('ai_provider_unreachable', $exception->errorCode);
    }

    public function testTheTransportMessageNeverReachesTheClient(): void
    {
        // Connection errors name hosts, ports and internal addresses.
        $exception = new AiProviderUnreachableException($this->networkFailure());

        self::assertStringNotContainsString('queue.fal.run', $exception->getMessage());
        self::assertStringNotContainsString('443', $exception->getMessage());
        self::assertNotNull($exception->getPrevious());
    }

    /**
     * Every route that turns a provider refusal into a clean response must
     * also handle never having reached the provider. A new AI route that
     * copies the refusal clause and forgets this one fails here rather than in
     * production.
     *
     * @dataProvider handlerProvider
     */
    public function testEveryAiRouteHandlesAnUnreachableProvider(string $handler): void
    {
        $source = file_get_contents(
            dirname(__DIR__, 3)
            . '/src/Presentation/RequestHandlers/Api/Ai/' . $handler . '.php'
        );

        self::assertIsString($source);
        self::assertStringContainsString(
            'catch (ClientExceptionInterface $th)',
            $source,
            $handler . ' lets a transport failure escape as a 500',
        );
        self::assertStringContainsString(
            'throw new AiProviderUnreachableException($th);',
            $source,
            $handler . ' catches the failure without naming it',
        );

        // Without the imports the type resolves inside the handler namespace,
        // matches nothing, and the 500 comes back silently — php -l stays green.
        self::assertStringContainsString(
            'use Psr\Http\Client\ClientExceptionInterface;',
            $source,
            $handler . ' is missing the ClientExceptionInterface import',
        );
        self::assertStringContainsString(
            'use Presentation\Exceptions\AiProviderUnreachableException;',
            $source,
            $handler . ' is missing the AiProviderUnreachableException import',
        );
    }

    /** @return array<string,array{string}> */
    public static function handlerProvider(): array
    {
        return array_combine(
            self::HANDLERS,
            array_map(static fn(string $h): array => [$h], self::HANDLERS),
        );
    }

    public function testTheListOfRoutesIsStillComplete(): void
    {
        // Guards the data provider itself: a new route converting provider
        // refusals must be added here, or this suite silently stops covering it.
        $directory = dirname(__DIR__, 3) . '/src/Presentation/RequestHandlers/Api/Ai';
        $converting = [];

        foreach (glob($directory . '/*.php') ?: [] as $path) {
            $source = (string) file_get_contents($path);
            if (str_contains($source, 'throw new AiProviderException($th);')) {
                $converting[] = basename($path, '.php');
            }
        }

        sort($converting);
        $expected = self::HANDLERS;
        sort($expected);

        self::assertSame($expected, $converting);
    }

    private function networkFailure(): NetworkExceptionInterface
    {
        return new class (
            'Failed to connect to queue.fal.run port 443 after 134 ms'
        ) extends RuntimeException implements NetworkExceptionInterface {
            public function getRequest(): RequestInterface
            {
                throw new RuntimeException('Not needed for this test.');
            }
        };
    }
}
