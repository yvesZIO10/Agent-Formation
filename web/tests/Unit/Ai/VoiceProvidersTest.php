<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Voice\Speech;
use Ai\Application\Voice\VoiceUnavailable;
use Ai\Infrastructure\Voice\ElevenLabsVoice;
use Ai\Infrastructure\Voice\OpenAiVoice;
use Ai\Infrastructure\Voice\PiperVoice;
use InvalidArgumentException;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Tests\Support\FakeGuardedClient;

/**
 * The voice-over adapters against fake servers: what is sent where, the WAV
 * read back with its length, and the key never in an error message.
 */
final class VoiceProvidersTest extends TestCase
{
    private const KEY = 'sk-test-secret-key-0123456789';

    public function testOpenAiSendsTheTextAndReadsTheWav(): void
    {
        $http = self::fake(new Response\TextResponse(self::wav(24000, 12000), 200, ['Content-Type' => 'audio/wav']));
        $speech = (new OpenAiVoice($http, new RequestFactory(), new StreamFactory(), self::KEY, 'nova', 'gpt-4o-mini-tts'))->synthesize('Cliquez sur « Valider ».');

        self::assertSame(500, $speech->durationMs);
        self::assertTrue($http->httpsOnly, 'Only over HTTPS.');
        $request = $http->requests[0];
        self::assertSame('https://api.openai.com/v1/audio/speech', (string) $request->getUri());
        self::assertSame('Bearer ' . self::KEY, $request->getHeaderLine('Authorization'));
        $body = json_decode((string) $request->getBody(), true);
        self::assertSame(['gpt-4o-mini-tts', 'nova', 'Cliquez sur « Valider ».', 'wav'], [$body['model'], $body['voice'], $body['input'], $body['response_format']]);
        self::assertStringContainsString('français', $body['instructions']);
    }

    public function testOpenAiRefusesAnUnknownVoiceWithoutCalling(): void
    {
        $http = self::fake(new Response\EmptyResponse());
        try {
            (new OpenAiVoice($http, new RequestFactory(), new StreamFactory(), self::KEY, model: 'gpt-4o-mini-tts'))->synthesize('x', 'robot');
            self::fail('An unknown voice must be refused.');
        } catch (VoiceUnavailable) {
            self::assertSame([], $http->requests);
        }
    }

    public function testTheKeyNeverLeaksInTheErrors(): void
    {
        $echo = new Response\JsonResponse(['error' => ['message' => 'Incorrect API key provided: ' . self::KEY]], 401);
        $broken = self::fake(new RuntimeException('connection reset ' . self::KEY));
        $cases = [
            fn() => (new OpenAiVoice(self::fake($echo), new RequestFactory(), new StreamFactory(), self::KEY, model: 'gpt-4o-mini-tts'))->synthesize('x'),
            fn() => (new OpenAiVoice($broken, new RequestFactory(), new StreamFactory(), self::KEY, model: 'gpt-4o-mini-tts'))->synthesize('x'),
            fn() => (new ElevenLabsVoice(self::fake($echo), new RequestFactory(), new StreamFactory(), self::KEY, 'abcdEFGH1234'))->synthesize('x'),
        ];
        foreach ($cases as $call) {
            try {
                $call();
                self::fail('The call must fail.');
            } catch (VoiceUnavailable $e) {
                self::assertStringNotContainsString(self::KEY, $e->getMessage());
            }
        }
    }

    public function testElevenLabsReadsPcmAndListsItsVoices(): void
    {
        $http = self::fake(
            new Response\JsonResponse(['voices' => [['voice_id' => 'abcdEFGH1234', 'name' => 'Léa'], ['name' => 'sans id']]]),
            new Response\TextResponse(str_repeat("\0\0", 48000), 200),
        );
        $voice = new ElevenLabsVoice($http, new RequestFactory(), new StreamFactory(), self::KEY, 'abcdEFGH1234');

        self::assertSame([['id' => 'abcdEFGH1234', 'label' => 'Léa']], $voice->voices());
        $speech = $voice->synthesize('Bonjour');
        self::assertSame(2000, $speech->durationMs);
        self::assertSame(2000, Speech::fromWav($speech->wav)->durationMs, 'The PCM becomes a readable WAV.');
        self::assertSame(self::KEY, $http->requests[1]->getHeaderLine('xi-api-key'));
        self::assertStringEndsWith('/v1/text-to-speech/abcdEFGH1234?output_format=pcm_24000', (string) $http->requests[1]->getUri());
    }

    public function testElevenLabsRefusesAVoiceThatIsNotAnId(): void
    {
        $this->expectException(VoiceUnavailable::class);
        (new ElevenLabsVoice(self::fake(), new RequestFactory(), new StreamFactory(), self::KEY))->synthesize('x', '../../v1/user');
    }

    public function testPiperPostsToItsAddress(): void
    {
        $http = new class (new Response\TextResponse(self::wav(22050, 22050), 200)) implements ClientInterface {
            /** @var list<RequestInterface> */
            public array $requests = [];

            public function __construct(private ResponseInterface $response)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->requests[] = $request;

                return $this->response;
            }
        };
        $piper = new PiperVoice($http, new RequestFactory(), new StreamFactory(), 'http://piper:5000');

        self::assertSame(1000, $piper->synthesize('Enregistrez.')->durationMs);
        self::assertSame('http://piper:5000/', (string) $http->requests[0]->getUri());
        self::assertSame(['text' => 'Enregistrez.'], json_decode((string) $http->requests[0]->getBody(), true));
        self::assertFalse((new PiperVoice($http, new RequestFactory(), new StreamFactory(), 'file:///etc/passwd'))->isConfigured());
    }

    public function testSpeechReadsTheLengthOfAWav(): void
    {
        self::assertSame(1500, Speech::fromWav(self::wav(16000, 24000))->durationMs);
        // Streamed WAVs (OpenAI) announce no data size: the rest of the file is the sound.
        $streamed = substr_replace(self::wav(16000, 16000), pack('V', 0xFFFFFFFF), 40, 4);
        self::assertSame(1000, Speech::fromWav($streamed)->durationMs);

        $this->expectException(InvalidArgumentException::class);
        Speech::fromWav('<html>not a sound</html>');
    }

    /** A mono 16-bit WAV of this many samples. */
    public function testGoogleSendsTheTextAndMakesItsPcmAWavWithItsCost(): void
    {
        // Half a second of 24 kHz PCM, as Gemini TTS gives it, and what the call used.
        $http = self::fake(new Response\JsonResponse([
            'candidates' => [['content' => ['parts' => [['inlineData' => ['mimeType' => 'audio/L16;codec=pcm;rate=24000', 'data' => base64_encode(str_repeat("\0\0", 12000))]]]]]],
            'usageMetadata' => ['promptTokenCount' => 20, 'candidatesTokenCount' => 13],
        ]));
        $google = new \Ai\Infrastructure\Voice\GoogleVoice($http, new RequestFactory(), new StreamFactory(), self::KEY);
        $speech = $google->synthesize('Cliquez sur « Valider ».', 'Puck');

        self::assertSame(500, $speech->durationMs);
        self::assertGreaterThan(0, $google->costMicroUsd('x', $speech));
        self::assertTrue($http->httpsOnly, 'Only over HTTPS.');
        $request = $http->requests[0];
        self::assertSame('https://generativelanguage.googleapis.com/v1beta/models/gemini-3.8-flash-tts:generateContent', (string) $request->getUri());
        self::assertSame(self::KEY, $request->getHeaderLine('x-goog-api-key'));
        $body = json_decode((string) $request->getBody(), true);
        self::assertSame(['AUDIO'], $body['generationConfig']['responseModalities']);
        self::assertSame('Puck', $body['generationConfig']['speechConfig']['voiceConfig']['prebuiltVoiceConfig']['voiceName']);
        self::assertSame('Cliquez sur « Valider ».', $body['contents'][0]['parts'][0]['text']);

        // An unknown voice falls back on the one of the back office; no key, no call.
        $none = self::fake();
        try {
            (new \Ai\Infrastructure\Voice\GoogleVoice($none, new RequestFactory(), new StreamFactory()))->synthesize('x');
            self::fail('Without a key, nothing is called.');
        } catch (VoiceUnavailable) {
            self::assertSame([], $none->requests);
        }
    }

    private static function wav(int $rate, int $samples): string
    {
        return Speech::fromPcm(str_repeat("\0\0", $samples), $rate)->wav;
    }

    private static function fake(ResponseInterface|RuntimeException ...$answers): FakeGuardedClient
    {
        return new FakeGuardedClient($answers);
    }

    public function testEachVoiceSaysWhatItCost(): void
    {
        [$requests, $streams, $http] = [new RequestFactory(), new StreamFactory(), new FakeGuardedClient([])];
        $minute = Speech::fromPcm(str_repeat("\0\0", 24000 * 60), 24000);
        $text = str_repeat('é', 1000);
        self::assertSame(15_000, (new OpenAiVoice($http, $requests, $streams, 'sk', model: 'gpt-4o-mini-tts'))->costMicroUsd($text, $minute), 'gpt-4o-mini-tts: $0.015 the minute');
        self::assertSame(15_000, (new OpenAiVoice($http, $requests, $streams, 'sk', model: 'tts-1'))->costMicroUsd($text, $minute), 'tts-1: $15 the million characters');
        self::assertSame(30_000, (new OpenAiVoice($http, $requests, $streams, 'sk', model: 'tts-1-hd'))->costMicroUsd($text, $minute));
        self::assertNull((new ElevenLabsVoice($http, $requests, $streams))->costMicroUsd($text, $minute), 'paid by its plan');
        self::assertSame(0, (new PiperVoice($http, $requests, $streams))->costMicroUsd($text, $minute), 'runs here');
    }
}
