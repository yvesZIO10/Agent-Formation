<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Http;

use InvalidArgumentException;
use Override;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Message\UriInterface;
use Shared\Infrastructure\Http\Exceptions\OutboundRequestException;
use Shared\Infrastructure\Http\Exceptions\RedirectRejectedException;
use Shared\Infrastructure\Http\Exceptions\RequestInterrupted;
use Shared\Infrastructure\Http\Exceptions\ResponseTooLargeException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/**
 * Fetches user-supplied URLs without letting them reach the server's own
 * network. See {@see AddressGuard} for what is refused and why.
 *
 * Three things the ordinary client does that this one does not:
 *
 * - Follow redirects on its own. Symfony's PSR-18 adapter follows up to 20
 *   of them inside the transport, where no hop can be checked -- one public
 *   URL answering "302 Location: http://169.254.169.254/" would walk straight
 *   past any check made on the first URL. Here every hop goes back through
 *   the guard.
 * - Resolve names itself. Each request connects to the address the guard
 *   approved, so a name cannot resolve one way for the check and another for
 *   the connection.
 * - Read without limit. The body is capped, and a response that passes the
 *   cap is abandoned mid-transfer rather than downloaded and discarded.
 *
 * It talks to Symfony's client directly instead of wrapping the PSR-18
 * adapter because the adapter hands back a lazily-read body: a size limit
 * would then trip during some later read in the caller, as a truncated
 * string, instead of here as an exception. Bodies are read in full, under
 * the cap, before this returns.
 */
final class GuardedHttpClient implements GuardedClientInterface
{
    /** Redirects followed before giving up. */
    public const MAX_REDIRECTS = 3;

    /** Default body limit: generous enough for a PDF behind a dataset URL. */
    public const DEFAULT_MAX_BYTES = 25 * 1024 * 1024;

    /** Default ceiling on a whole request, including every redirect hop. */
    public const DEFAULT_MAX_DURATION = 300.0;

    /** Default seconds without a byte before the connection is abandoned. */
    public const DEFAULT_IDLE_TIMEOUT = 30.0;

    private const REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    /** Never carried to another origin by a redirect. */
    private const CREDENTIAL_HEADERS = [
        'Authorization',
        'Proxy-Authorization',
        'Cookie',
        'X-Api-Key',
    ];

    /** @var (\Closure():bool)|null */
    private static ?\Closure $abandon = null;

    private readonly HttpClientInterface $http;

    private bool $httpsOnly = false;
    private int $maxBytes = self::DEFAULT_MAX_BYTES;
    private float $maxDuration = self::DEFAULT_MAX_DURATION;
    private float $idleTimeout = self::DEFAULT_IDLE_TIMEOUT;

    public function __construct(
        private readonly AddressGuard $guard,
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
        private readonly UriFactoryInterface $uris,
    ) {
        $this->http = HttpClient::create();
    }

    /**
     * Asked while any request of this process waits or reads, at least once a second: true abandons it with a
     * {@see RequestInterrupted}. How a stop reaches a work in the middle of a long call, whichever tool makes it.
     *
     * @param (\Closure():bool)|null $asked
     */
    public static function abandonWhen(?\Closure $asked): void
    {
        self::$abandon = $asked;
    }

    #[Override]
    public function withHttpsOnly(): static
    {
        $clone = clone $this;
        $clone->httpsOnly = true;

        return $clone;
    }

    #[Override]
    public function withMaxBytes(int $bytes): static
    {
        $clone = clone $this;
        $clone->maxBytes = max(1, $bytes);

        return $clone;
    }

    #[Override]
    public function withMaxDuration(float $seconds): static
    {
        $clone = clone $this;
        $clone->maxDuration = max(1.0, $seconds);

        return $clone;
    }

    #[Override]
    public function withIdleTimeout(float $seconds): static
    {
        $clone = clone $this;
        $clone->idleTimeout = max(1.0, $seconds);

        return $clone;
    }

    #[Override]
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        // The buffered path is the streaming path read to the end, so the
        // two can never drift apart in what they check.
        return $this->sendStreaming($request)
            ->toPsrResponse($this->responses, $this->streams);
    }

    #[Override]
    public function sendStreaming(RequestInterface $request): StreamedResponse
    {
        for ($hop = 0;; $hop++) {
            $target = $this->guard->check($request->getUri(), $this->httpsOnly);

            if (!$target->isLiteral) {
                // Carry the normalised name -- lowercased and IDN-encoded --
                // so the pinned address is looked up under the exact host
                // the transport will use.
                $request = $request->withUri(
                    $request->getUri()->withHost($target->host)->withFragment('')
                );
            }

            $response = $this->open($request, $target);
            $status = $response->getStatusCode();

            if (!in_array($status, self::REDIRECT_STATUSES, true)) {
                return $response;
            }

            $location = $response->getHeaderLine('Location');

            if ($location === '') {
                // A redirect with nowhere to go is just a response.
                return $response;
            }

            // The body of a redirect is never wanted.
            $response->cancel();

            if ($hop >= self::MAX_REDIRECTS) {
                throw new RedirectRejectedException(sprintf(
                    'Gave up after %d redirects.',
                    self::MAX_REDIRECTS
                ));
            }

            $request = $this->follow($request, $status, $location);
        }
    }

    /**
     * Send one request -- one hop -- and return as soon as the status and
     * headers have arrived.
     *
     * @throws OutboundRequestException
     */
    private function open(
        RequestInterface $request,
        ResolvedTarget $target
    ): StreamedResponse {
        $headers = [];

        foreach ($request->getHeaders() as $name => $values) {
            // Always derived from the validated URL. A caller-set Host would
            // otherwise let a request to an approved public address select a
            // private virtual host on the same machine.
            if (strcasecmp($name, 'Host') !== 0) {
                $headers[$name] = $values;
            }
        }

        $body = $request->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        $max = $this->maxBytes;

        $options = [
            'headers' => $headers,
            'body' => $body->getContents(),
            'max_redirects' => 0,
            'timeout' => $this->idleTimeout,
            'max_duration' => $this->maxDuration,
            'on_progress' => static function (
                int $received,
                int $expected
            ) use ($max): void {
                if (self::$abandon !== null && (self::$abandon)()) {
                    throw new RequestInterrupted();
                }
                // Checked against the declared length as soon as the headers
                // arrive, so an oversized body is refused before any of it is
                // read. What actually arrives is counted as it is read.
                if ($expected > $max || $received > $max) {
                    throw new ResponseTooLargeException(sprintf(
                        'The response is larger than the %s limit, so it '
                            . 'was not read.',
                        self::formatBytes($max)
                    ));
                }
            },
        ];

        if (!$target->isLiteral) {
            $options['resolve'] = [$target->host => $target->ip];
        }

        try {
            $response = $this->http->request(
                $request->getMethod(),
                (string) $request->getUri(),
                $options
            );

            // Blocks until the headers are in; the body is left unread.
            $status = $response->getStatusCode();
            $received = $response->getHeaders(false);
        } catch (TransportExceptionInterface $e) {
            throw self::translate($e);
        }

        return new StreamedResponse(
            $this->http,
            $response,
            $status,
            $received,
            $this->idleTimeout,
            $this->maxBytes
        );
    }

    /**
     * Turn a transport failure into one of this client's exceptions,
     * keeping the size-limit refusal or the stop intact when that is what aborted it.
     *
     * @internal Shared with StreamedResponse.
     */
    public static function translate(TransportExceptionInterface $e): OutboundRequestException
    {
        $ours = self::findCause($e, ResponseTooLargeException::class) ?? self::findCause($e, RequestInterrupted::class);

        if ($ours !== null) {
            return $ours;
        }

        return new OutboundRequestException(
            sprintf('Could not fetch the address: %s', $e->getMessage()),
            0,
            $e
        );
    }

    /**
     * The request to send for a redirect.
     *
     * @throws RedirectRejectedException
     */
    private function follow(
        RequestInterface $request,
        int $status,
        string $location
    ): RequestInterface {
        $from = $request->getUri();

        try {
            $to = $this->resolve($from, $location);
        } catch (InvalidArgumentException) {
            throw new RedirectRejectedException(
                'The server redirected to an address that could not be read.'
            );
        }

        $method = $request->getMethod();

        if ($status === 303 && $method !== 'HEAD') {
            // "See other": fetch the answer with GET, without the body.
            $request = $request
                ->withMethod('GET')
                ->withBody($this->streams->createStream(''))
                ->withoutHeader('Content-Type')
                ->withoutHeader('Content-Length');
        } elseif (
            in_array($status, [301, 302], true)
            && !in_array($method, ['GET', 'HEAD'], true)
        ) {
            // Browsers quietly turn these into a GET. A client that did the
            // same would drop the request body and read an unrelated page as
            // the answer, so it is refused instead. 307 and 308 exist for a
            // server that means to keep the method.
            throw new RedirectRejectedException(sprintf(
                'The server answered a %s with a %d redirect, which cannot '
                    . 'be followed without changing the request.',
                $method,
                $status
            ));
        }

        if (!self::sameOrigin($from, $to)) {
            foreach (self::CREDENTIAL_HEADERS as $header) {
                $request = $request->withoutHeader($header);
            }
        }

        return $request->withUri($to);
    }

    /**
     * Resolve a Location value against the URL that returned it (RFC 3986,
     * section 5.2).
     *
     * @throws InvalidArgumentException
     */
    private function resolve(UriInterface $base, string $reference): UriInterface
    {
        $ref = $this->uris->createUri(trim($reference));

        if ($ref->getScheme() !== '') {
            return $ref->withPath(self::removeDotSegments($ref->getPath()))
                ->withFragment('');
        }

        $target = $base->withFragment('');

        if ($ref->getAuthority() !== '') {
            return $ref
                ->withScheme($base->getScheme())
                ->withPath(self::removeDotSegments($ref->getPath()))
                ->withFragment('');
        }

        if ($ref->getPath() === '') {
            return $ref->getQuery() !== ''
                ? $target->withQuery($ref->getQuery())
                : $target;
        }

        if (str_starts_with($ref->getPath(), '/')) {
            $path = $ref->getPath();
        } else {
            $basePath = $base->getPath();
            $directory = $basePath === '' && $base->getAuthority() !== ''
                ? '/'
                : substr($basePath, 0, (int) strrpos($basePath, '/') + 1);
            $path = $directory . $ref->getPath();
        }

        return $target
            ->withPath(self::removeDotSegments($path))
            ->withQuery($ref->getQuery());
    }

    private static function removeDotSegments(string $path): string
    {
        $output = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                if (count($output) > 1) {
                    array_pop($output);
                }
            } elseif ($segment !== '.') {
                $output[] = $segment;
            }
        }

        $result = implode('/', $output);

        // A trailing "." or ".." names a directory.
        if (preg_match('#/\.\.?$#', $path) === 1 && !str_ends_with($result, '/')) {
            $result .= '/';
        }

        return $result;
    }

    private static function sameOrigin(UriInterface $a, UriInterface $b): bool
    {
        return strtolower($a->getScheme()) === strtolower($b->getScheme())
            && strtolower($a->getHost()) === strtolower($b->getHost())
            && self::port($a) === self::port($b);
    }

    private static function port(UriInterface $uri): ?int
    {
        return $uri->getPort() ?? match (strtolower($uri->getScheme())) {
            'http' => 80,
            'https' => 443,
            default => null,
        };
    }

    /**
     * @template T of Throwable
     * @param class-string<T> $class
     * @return T|null
     */
    private static function findCause(Throwable $e, string $class): ?Throwable
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof $class) {
                return $current;
            }
        }

        return null;
    }

    /**
     * @internal Shared with StreamedResponse.
     */
    public static function formatBytes(int $bytes): string
    {
        return $bytes >= 1024 * 1024
            ? round($bytes / 1024 / 1024, 1) . ' MB'
            : round($bytes / 1024, 1) . ' KB';
    }
}
