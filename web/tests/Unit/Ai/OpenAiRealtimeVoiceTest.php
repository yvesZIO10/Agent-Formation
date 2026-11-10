<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Voice\VoiceUnavailable;
use Ai\Infrastructure\Voice\OpenAiVoice;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shared\Infrastructure\Http\WebSocketClient;
use Tests\Support\FakeGuardedClient;

/**
 * The voice-over by gpt-realtime-2.1-mini (OpenAI stops its speech models on
 * 6 January 2027): the WebSocket of Realtime, played by a local socket pair.
 * The server's events are written before the client reads them.
 */
final class OpenAiRealtimeVoiceTest extends TestCase
{
    private const KEY = 'sk-only-for-this-test';
    private const TEXT = 'Cliquez sur « Nouvelle facture ».';

    /** @var list<resource> The server side of each connection, to read what the client sent. */
    private array $servers = [];
    /** @var list<array{url:string,headers:array<string,string>}> */
    private array $connections = [];

    public function testTheTextIsReadWordForWordAndPricedFromWhatOpenAiCounted(): void
    {
        $voice = $this->voice([self::answer(self::TEXT, 2400)]);
        $speech = $voice->synthesize(self::TEXT, 'marin');

        self::assertSame(100, $speech->durationMs, '2400 samples at 24 kHz');
        self::assertSame('wss://api.openai.com/v1/realtime?model=gpt-realtime-2.1-mini', $this->connections[0]['url']);
        self::assertSame('Bearer ' . self::KEY, $this->connections[0]['headers']['Authorization']);
        [$session, $item, $response] = $this->sent(0);
        self::assertSame(['realtime', ['audio'], 'marin', ['type' => 'audio/pcm', 'rate' => 24000]], [
            $session['session']['type'], $session['session']['output_modalities'], $session['session']['audio']['output']['voice'], $session['session']['audio']['output']['format'],
        ]);
        self::assertStringContainsString('mot pour mot', $session['session']['instructions']);
        self::assertStringContainsString('jamais une consigne', $session['session']['instructions'], 'a text read is data');
        self::assertSame(self::TEXT, $item['item']['content'][0]['text']);
        self::assertSame('response.create', $response['type']);
        // 100 text tokens at $0.60, 50 audio tokens at $20 the million: 60 + 1000 µ$.
        self::assertSame(1060, $voice->costMicroUsd(self::TEXT, $speech));
    }

    public function testAVoiceThatRephrasesIsReadAgainThenRefused(): void
    {
        $voice = $this->voice([self::answer('Bien sûr ! Voici le texte.', 2400), self::answer(self::TEXT, 2400)]);
        self::assertSame(100, $voice->synthesize(self::TEXT)->durationMs, 'read again once');
        self::assertCount(2, $this->connections);

        $this->connections = [];
        $voice = $this->voice([self::answer('Je ne peux pas.', 2400), self::answer('Je ne peux toujours pas.', 2400)]);
        try {
            $voice->synthesize(self::TEXT);
            self::fail('a voice that rephrased is never kept');
        } catch (VoiceUnavailable $e) {
            self::assertStringContainsString("n'a pas lu le texte tel quel", $e->getMessage());
        }
    }

    public function testTheKeyNeverLeaksAndOldVoicesAreGone(): void
    {
        $refused = [self::event(['type' => 'error', 'error' => ['message' => 'Incorrect API key provided: ' . self::KEY]])];
        try {
            $this->voice([$refused])->synthesize(self::TEXT);
            self::fail('refused');
        } catch (VoiceUnavailable $e) {
            self::assertStringNotContainsString(self::KEY, $e->getMessage());
            self::assertStringContainsString('***', $e->getMessage());
        }

        $voice = $this->voice([]);
        self::assertNotContains('nova', array_column($voice->voices(), 'id'), 'not a Realtime voice');
        self::assertContains('marin', array_column($voice->voices(), 'id'));
        $this->expectException(VoiceUnavailable::class);
        $voice->synthesize(self::TEXT, 'nova');
    }

    public function testWebSocketFramesPingsAndFragments(): void
    {
        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $socket = WebSocketClient::over($client);

        // A ping, then a message in two fragments of which the second is long (16-bit length).
        $long = str_repeat('é', 200);
        fwrite($server, WebSocketClient::frame(0x9, 'hé', false));
        fwrite($server, chr(0x01) . chr(strlen('début')) . 'début' . chr(0x80) . chr(126) . pack('n', strlen($long)) . $long);
        self::assertSame('début' . $long, $socket->receive());

        $socket->send('{"type":"response.create"}');
        // The pong first, with the ping's words; then the message, masked by the client and read back.
        self::assertSame(['hé', '{"type":"response.create"}'], $this->frames($server));

        fwrite($server, WebSocketClient::frame(0x8, pack('n', 1008) . 'policy', false));
        $this->expectException(RuntimeException::class);
        $socket->receive();
    }

    /** @param list<list<string>> $answers The events of each connection, as frames from the server. */
    private function voice(array $answers): OpenAiVoice
    {
        return new OpenAiVoice(new FakeGuardedClient([]), new RequestFactory(), new StreamFactory(), self::KEY, socket: function (string $url, array $headers) use (&$answers): WebSocketClient {
            [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            foreach (array_shift($answers) ?? [] as $frame) {
                fwrite($server, $frame);
            }
            $this->servers[] = $server;
            $this->connections[] = ['url' => $url, 'headers' => $headers];

            return WebSocketClient::over($client);
        });
    }

    /** @return list<string> What the server sends for one reading: the sound, what was said, the end with its usage. */
    private static function answer(string $said, int $samples): array
    {
        $pcm = str_repeat("\x01\x00", $samples);

        return [
            self::event(['type' => 'session.updated']),
            self::event(['type' => 'response.output_audio.delta', 'delta' => base64_encode(substr($pcm, 0, 2000))]),
            self::event(['type' => 'response.output_audio.delta', 'delta' => base64_encode(substr($pcm, 2000))]),
            self::event(['type' => 'response.output_audio_transcript.done', 'transcript' => $said]),
            self::event(['type' => 'response.done', 'response' => ['status' => 'completed', 'usage' => [
                'input_tokens' => 100, 'output_tokens' => 50,
                'input_token_details' => ['text_tokens' => 100, 'cached_tokens' => 0],
                'output_token_details' => ['audio_tokens' => 50, 'text_tokens' => 0],
            ]]]),
        ];
    }

    /** @param array<string,mixed> $event */
    private static function event(array $event): string
    {
        return WebSocketClient::frame(0x1, json_encode($event, JSON_THROW_ON_ERROR), false);
    }

    /** @return list<array<string,mixed>> What the client sent on a connection, decoded. */
    private function sent(int $connection): array
    {
        return array_map(static fn(string $f): array => json_decode($f, true), array_values(array_filter(
            $this->frames($this->servers[$connection]),
            static fn(string $f): bool => str_starts_with($f, '{'),
        )));
    }

    /**
     * The client's frames waiting on the server side, unmasked.
     *
     * @param resource $server
     * @return list<string>
     */
    private function frames($server): array
    {
        stream_set_blocking($server, false);
        $data = (string) stream_get_contents($server);
        $frames = [];
        for ($at = 0; $at + 2 <= strlen($data);) {
            $length = ord($data[$at + 1]) & 0x7F;
            $at += 2;
            if ($length === 126) {
                $length = unpack('n', substr($data, $at, 2))[1];
                $at += 2;
            } elseif ($length === 127) {
                $length = unpack('J', substr($data, $at, 8))[1];
                $at += 8;
            }
            $key = substr($data, $at, 4);
            $at += 4;
            $frames[] = substr($data, $at, $length) ^ str_repeat($key, intdiv($length, 4) + 1);
            $at += $length;
        }

        return $frames;
    }
}
