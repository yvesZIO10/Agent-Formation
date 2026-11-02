<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Http;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;

/**
 * A PSR-18 client for fetching URLs that a user, rather than the
 * administrator, supplied.
 *
 * A separate interface rather than a decorated ClientInterface so every
 * injection site says, in its constructor, which kind of URL it handles --
 * and so a search for this name lists every place the application reaches
 * out on a user's behalf.
 *
 * Refusals are thrown as Shared\Infrastructure\Http\Exceptions\*, all of
 * which implement PSR-18's ClientExceptionInterface.
 */
interface GuardedClientInterface extends ClientInterface
{
    /** A copy that refuses plain http, including on a redirect hop. */
    public function withHttpsOnly(): static;

    /** A copy that aborts once a response body passes this many bytes. */
    public function withMaxBytes(int $bytes): static;

    /** A copy that gives up on a request after this many seconds in total. */
    public function withMaxDuration(float $seconds): static;

    /**
     * A copy that abandons a response once it has sent nothing for this
     * many seconds. Raise it for calls that legitimately work in silence.
     */
    public function withIdleTimeout(float $seconds): static;

    /**
     * Send a request and return as soon as the status and headers arrive,
     * leaving the body to be read incrementally.
     *
     * For protocols that interleave messages on one response. Every guard
     * of sendRequest() still applies: the address check, the checked
     * redirects, the size cap and both timeouts.
     */
    public function sendStreaming(RequestInterface $request): StreamedResponse;
}
