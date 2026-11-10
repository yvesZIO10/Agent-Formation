<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Http;

use RuntimeException;

/**
 * A small WebSocket client (RFC 6455), over TLS only: what the voice-over
 * needs to speak with OpenAI Realtime (`wss://api.openai.com`). Text
 * messages, fragments, ping and pong; a deadline for the whole exchange and
 * a size limit per message.
 *
 * ponytail: one connection at a time, no extensions, no compression; a
 * library (phrity/websocket) when the platform needs more.
 */
final class WebSocketClient
{
    private const GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    /** @param resource $socket */
    private function __construct(
        private $socket,
        private float $deadline,
        private int $maxBytes,
    ) {
    }

    /**
     * @param array<string,string> $headers
     * @throws RuntimeException The server could not be reached or refused the upgrade.
     */
    public static function connect(string $url, array $headers, float $seconds = 60.0, int $maxBytes = 32 * 1024 * 1024): self
    {
        $parts = parse_url($url);
        if (($parts['scheme'] ?? '') !== 'wss' || !isset($parts['host'])) {
            throw new RuntimeException('Only wss:// is allowed.');
        }
        $host = $parts['host'];
        $port = $parts['port'] ?? 443;
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true]]);
        $socket = @stream_socket_client("tls://{$host}:{$port}", $code, $error, min(15.0, $seconds), STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            throw new RuntimeException("Unreachable: {$error}");
        }
        $client = new self($socket, microtime(true) + $seconds, $maxBytes);

        $key = base64_encode(random_bytes(16));
        $request = 'GET ' . ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '') . " HTTP/1.1\r\n"
            . "Host: {$host}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\n";
        foreach ($headers as $name => $value) {
            $request .= "{$name}: {$value}\r\n";
        }
        $client->write($request . "\r\n");

        $head = '';
        while (!str_contains($head, "\r\n\r\n")) {
            $head .= $client->read(1);
            if (strlen($head) > 16384) {
                throw new RuntimeException('Upgrade answer too long.');
            }
        }
        $status = (int) (explode(' ', $head, 3)[1] ?? 0);
        $accept = base64_encode(sha1($key . self::GUID, true));
        if ($status !== 101 || stripos($head, "Sec-WebSocket-Accept: {$accept}") === false) {
            // What the server said, for the message: its body is a JSON error, a few kB at most.
            $body = '';
            stream_set_blocking($socket, false);
            $body = (string) stream_get_contents($socket, 4096);
            fclose($socket);
            throw new RuntimeException("Upgrade refused ({$status}): " . trim($body));
        }

        return $client;
    }

    /**
     * A connection already upgraded: for tests, over a local socket pair.
     *
     * @param resource $stream
     */
    public static function over($stream, float $seconds = 5.0, int $maxBytes = 1024 * 1024): self
    {
        return new self($stream, microtime(true) + $seconds, $maxBytes);
    }

    public function send(string $text): void
    {
        $this->write(self::frame(0x1, $text, true));
    }

    /**
     * The next text message, its fragments joined. A ping is answered on the way.
     *
     * @throws RuntimeException Closed, too large, or too late.
     */
    public function receive(): string
    {
        $message = '';
        while (true) {
            [$fin, $opcode, $payload] = $this->frameIn();
            if ($opcode === 0x9) {
                $this->write(self::frame(0xA, $payload, true));
                continue;
            }
            if ($opcode === 0xA) {
                continue;
            }
            if ($opcode === 0x8) {
                throw new RuntimeException('Closed by the server' . (strlen($payload) > 2 ? ': ' . substr($payload, 2) : '.'));
            }
            $message .= $payload;
            if (strlen($message) > $this->maxBytes) {
                throw new RuntimeException('Message too large.');
            }
            if ($fin) {
                return $message;
            }
        }
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            @fwrite($this->socket, self::frame(0x8, pack('n', 1000), true));
            fclose($this->socket);
        }
    }

    /** One frame; a client masks what it sends, a server does not. */
    public static function frame(int $opcode, string $payload, bool $mask): string
    {
        $length = strlen($payload);
        $head = chr(0x80 | $opcode);
        $bit = $mask ? 0x80 : 0;
        $head .= match (true) {
            $length < 126 => chr($bit | $length),
            $length < 65536 => chr($bit | 126) . pack('n', $length),
            default => chr($bit | 127) . pack('J', $length),
        };
        if (!$mask) {
            return $head . $payload;
        }
        $key = random_bytes(4);

        return $head . $key . ($payload ^ str_repeat($key, intdiv($length, 4) + 1));
    }

    /** @return array{0:bool,1:int,2:string} */
    private function frameIn(): array
    {
        $head = $this->read(2);
        $fin = (ord($head[0]) & 0x80) !== 0;
        $opcode = ord($head[0]) & 0x0F;
        $masked = (ord($head[1]) & 0x80) !== 0;
        $length = ord($head[1]) & 0x7F;
        if ($length === 126) {
            $length = unpack('n', $this->read(2))[1];
        } elseif ($length === 127) {
            $length = unpack('J', $this->read(8))[1];
        }
        if ($length > $this->maxBytes) {
            throw new RuntimeException('Frame too large.');
        }
        $key = $masked ? $this->read(4) : '';
        $payload = $length > 0 ? $this->read($length) : '';

        return [$fin, $opcode, $masked ? $payload ^ str_repeat($key, intdiv($length, 4) + 1) : $payload];
    }

    private function read(int $bytes): string
    {
        $data = '';
        while (strlen($data) < $bytes) {
            $left = $this->deadline - microtime(true);
            if ($left <= 0) {
                throw new RuntimeException('Too late.');
            }
            stream_set_timeout($this->socket, (int) $left, (int) (fmod($left, 1) * 1e6));
            $chunk = fread($this->socket, $bytes - strlen($data));
            if ($chunk === false || ($chunk === '' && feof($this->socket))) {
                throw new RuntimeException('Connection lost.');
            }
            $data .= $chunk;
        }

        return $data;
    }

    private function write(string $data): void
    {
        while ($data !== '') {
            $written = @fwrite($this->socket, $data);
            if ($written === false || $written === 0) {
                throw new RuntimeException('Connection lost.');
            }
            $data = substr($data, $written);
        }
    }
}
