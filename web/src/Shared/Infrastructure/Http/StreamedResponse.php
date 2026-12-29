<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Http;

use Generator;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface as PsrResponse;
use Psr\Http\Message\StreamFactoryInterface;
use Shared\Infrastructure\Http\Exceptions\OutboundRequestException;
use Shared\Infrastructure\Http\Exceptions\ResponseTooLargeException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Throwable;

/**
 * A response from the guarded client whose status and headers have arrived
 * but whose body has not been read.
 *
 * For protocols that interleave messages on one response -- an event stream
 * that sends a request of its own and waits for the answer before sending
 * the one the caller is waiting for. Reading such a body to the end before
 * looking at it would wait forever.
 *
 * The body is still capped and still times out: every chunk counts towards
 * the size limit, and a stream that goes quiet for longer than the idle
 * timeout is abandoned.
 */
final class StreamedResponse
{
    private int $received = 0;
    private bool $consumed = false;
    /** @var (\Closure(string):void)|null */
    private ?\Closure $onChunk = null;
    /** @var (\Closure():void)|null */
    private ?\Closure $onEnd = null;
    /** @var (\Closure(string):string)|null */
    private ?\Closure $rewrite = null;

    /**
     * @param array<string,list<string>> $headers Lowercased names.
     */
    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly ResponseInterface $response,
        private readonly int $status,
        private readonly array $headers,
        private float $idleTimeout,
        private readonly int $maxBytes,
    ) {
    }

    public function getStatusCode(): int
    {
        return $this->status;
    }

    public function getHeaderLine(string $name): string
    {
        return implode(', ', $this->headers[strtolower($name)] ?? []);
    }

    /**
     * The media type without parameters, lowercased: "text/event-stream".
     */
    public function getMediaType(): string
    {
        return strtolower(trim(explode(';', $this->getHeaderLine('content-type'))[0]));
    }

    /** Once it has started, a stream known to give a sign of life regularly is given up sooner than one still awaited. */
    public function quietAtMost(float $seconds): self
    {
        $this->idleTimeout = $seconds;

        return $this;
    }

    /**
     * Sees every piece the caller reads, then the end of the reading, however it ends (to the last piece,
     * stopped early, or failed): how the credits read the `usage` of an answer streamed to someone else.
     *
     * @param callable(string):void $onChunk
     * @param callable():void $onEnd
     */
    public function observe(callable $onChunk, callable $onEnd): self
    {
        $this->onChunk = $onChunk(...);
        $this->onEnd = $onEnd(...);

        return $this;
    }

    /**
     * Each piece rewritten before anyone reads it: a protocol turned into another. It keeps what is not complete yet.
     *
     * @param callable(string):string $rewrite
     */
    public function through(callable $rewrite): self
    {
        $this->rewrite = $rewrite(...);

        return $this;
    }

    /**
     * The body, piece by piece as it arrives. Stop iterating -- and call
     * {@see cancel()} -- as soon as you have what you need.
     *
     * @return Generator<int,string>
     * @throws OutboundRequestException
     */
    public function chunks(): Generator
    {
        if ($this->consumed) {
            throw new OutboundRequestException('The response body was already read.');
        }

        $this->consumed = true;

        try {
            foreach ($this->http->stream($this->response, $this->idleTimeout) as $chunk) {
                if ($chunk->isTimeout()) {
                    $this->cancel();

                    throw new OutboundRequestException(sprintf(
                        'The server sent nothing for %d seconds, so the '
                            . 'request was abandoned.',
                        (int) $this->idleTimeout
                    ));
                }

                $content = $chunk->getContent();

                if ($content === '') {
                    continue;
                }

                $this->received += strlen($content);

                if ($this->received > $this->maxBytes) {
                    $this->cancel();

                    throw new ResponseTooLargeException(sprintf(
                        'The response is larger than the %s limit, so it '
                            . 'was not read.',
                        GuardedHttpClient::formatBytes($this->maxBytes)
                    ));
                }

                if ($this->rewrite !== null && ($content = ($this->rewrite)($content)) === '') {
                    continue;
                }

                if ($this->onChunk !== null) {
                    ($this->onChunk)($content);
                }

                yield $content;
            }
        } catch (TransportExceptionInterface $e) {
            throw GuardedHttpClient::translate($e);
        } finally {
            if ($this->onEnd !== null) {
                [$end, $this->onEnd] = [$this->onEnd, null];
                $end();
            }
        }
    }

    /**
     * The whole body, under the same limits.
     *
     * @throws OutboundRequestException
     */
    public function body(): string
    {
        $body = '';

        foreach ($this->chunks() as $chunk) {
            $body .= $chunk;
        }

        return $body;
    }

    /**
     * Stop the transfer. Closing a request's response stream is also how a
     * streaming protocol tells the server to stop working on it.
     */
    public function cancel(): void
    {
        try {
            $this->response->cancel();
        } catch (Throwable) {
            // Already finished or already closed.
        }
    }

    /**
     * Read the rest of the body and return it as an ordinary PSR-7
     * response.
     *
     * @throws OutboundRequestException
     */
    public function toPsrResponse(
        ResponseFactoryInterface $responses,
        StreamFactoryInterface $streams
    ): PsrResponse {
        $psr = $responses->createResponse($this->status);

        foreach ($this->headers as $name => $values) {
            foreach ($values as $value) {
                try {
                    $psr = $psr->withAddedHeader($name, $value);
                } catch (\InvalidArgumentException) {
                    // A header PSR-7 cannot represent is dropped, as the PSR-18
                    // adapter does.
                }
            }
        }

        return $psr->withBody($streams->createStream($this->body()));
    }
}
