<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Exceptions\ApiException;
use Ai\Infrastructure\Services\Azure\Client;
use Ai\Infrastructure\Services\Azure\ClientException;
use Ai\Infrastructure\Services\Azure\SpeechService;
use Ai\Infrastructure\Services\CostCalculator;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Voice\Domain\Entities\VoiceEntity;
use Voice\Domain\ValueObjects\Gender;

/**
 * US-110: the table of voice samples is data used by the Azure voice list,
 * not dead code. It lives in data/ and the service still reads it.
 */
final class AzureSpeechVoiceListTest extends TestCase
{
    private const SAMPLES = 'data/azure-voice-samples.php';

    public function testSampleTableIsDataOutsideTheSourceTree(): void
    {
        $root = dirname(__DIR__, 3);

        self::assertFileExists($root . '/' . self::SAMPLES);
        self::assertFileDoesNotExist($root . '/src/Ai/Infrastructure/Services/Azure/samples.php');
    }

    public function testSampleTableOnlyPointsToTheProvider(): void
    {
        $samples = require dirname(__DIR__, 3) . '/' . self::SAMPLES;

        self::assertIsArray($samples);
        self::assertGreaterThan(400, count($samples));
        foreach ($samples as $voice => $url) {
            self::assertMatchesRegularExpression('/\A[A-Za-z0-9:-]+\z/', (string) $voice);
            if ($url === null) {
                // A voice without a published sample: the service skips it.
                continue;
            }
            self::assertStringStartsWith('https://', $url, (string) $voice);
            self::assertStringEndsWith('.blob.core.windows.net', (string) parse_url($url, PHP_URL_HOST), (string) $voice);
        }
    }

    public function testVoiceOfTheProviderGetsItsSample(): void
    {
        $voices = $this->voices(new JsonResponse([
            [
                'ShortName' => 'fr-CA-ThierryNeural',
                'DisplayName' => 'Thierry',
                'Gender' => 'Male',
                'Locale' => 'fr-CA',
                'StyleList' => ['cheerful'],
            ],
            [
                'ShortName' => 'xx-XX-VoiceWithoutSampleNeural',
                'DisplayName' => 'Unknown',
                'Gender' => 'Female',
                'Locale' => 'fr-FR',
            ],
        ]));

        // A voice without a published sample is not offered.
        self::assertCount(1, $voices);
        self::assertSame('fr-CA-ThierryNeural', $voices[0]->getExternalId()->value);
        self::assertSame(Gender::MALE, $voices[0]->getGender());
        self::assertSame(
            'https://speechstudioprodpublicsa.blob.core.windows.net/ttsvoice/Masterpieces/fr-CA-Thierry-General-audio.wav',
            $voices[0]->getSampleUrl()->value,
        );
    }

    public function testUnconfiguredProviderOffersNoVoice(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('sendRequest')->willThrowException(new ClientException('Azure is not configured'));

        self::assertSame([], iterator_to_array($this->service($client)->getVoiceList(), false));
    }

    public function testProviderErrorIsReported(): void
    {
        $this->expectException(ApiException::class);

        $this->voices(new JsonResponse(['error' => 'unavailable'], 503));
    }

    /** @return list<VoiceEntity> */
    private function voices(ResponseInterface $response): array
    {
        $client = $this->createMock(Client::class);
        $client->method('sendRequest')
            ->with('GET', '/cognitiveservices/voices/list')
            ->willReturn($response);

        return iterator_to_array($this->service($client)->getVoiceList(), false);
    }

    private function service(Client $client): SpeechService
    {
        return new SpeechService($client, $this->createStub(CostCalculator::class), new StreamFactory());
    }
}
