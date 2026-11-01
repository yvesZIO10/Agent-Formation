<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Payments\Gateways\PayPal;

use Billing\Infrastructure\Payments\PaymentModeSelector;
use Easy\Container\Attributes\Inject;
use InvalidArgumentException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

class Client
{
    private const BASE_URLS = [
        'sandbox' => 'https://api-m.sandbox.paypal.com',
        'live' => 'https://api-m.paypal.com'
    ];

    private ?string $clientId;
    private ?string $secret;
    private string $mode;

    /**
     * @param ClientInterface $client
     * @param RequestFactoryInterface $requestFactory
     * @param StreamFactoryInterface $streamFactory
     * @param PaymentModeSelector $modeSelector
     * @param null|string $mode
     * @param null|string $sandboxClientId
     * @param null|string $sandboxSecret
     * @param null|string $liveClientId
     * @param null|string $liveSecret
     * @return void
     */
    public function __construct(
        private ClientInterface $client,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        PaymentModeSelector $modeSelector,
        #[Inject('option.paypal.mode')]
        ?string $mode = 'sandbox',
        #[Inject('option.paypal.sandbox.client_id')]
        ?string $sandboxClientId = null,
        #[Inject('option.paypal.sandbox.secret_key')]
        ?string $sandboxSecret = null,
        #[Inject('option.paypal.live.client_id')]
        ?string $liveClientId = null,
        #[Inject('option.paypal.live.secret_key')]
        ?string $liveSecret = null,
    ) {
        $this->mode = $modeSelector->normalize(
            $mode,
            ['sandbox', 'live'],
            'sandbox'
        );
        $this->clientId = $modeSelector->select(
            $this->mode,
            [
                'sandbox' => $sandboxClientId,
                'live' => $liveClientId,
            ],
            'sandbox'
        );
        $this->secret = $modeSelector->select(
            $this->mode,
            [
                'sandbox' => $sandboxSecret,
                'live' => $liveSecret,
            ],
            'sandbox'
        );
    }

    /**
     * @param string $method
     * @param string $path
     * @param array $body
     * @param array $params
     * @param array $headers
     * @return ResponseInterface
     * @throws InvalidArgumentException
     * @throws ClientExceptionInterface
     */
    public function sendRequest(
        string $method,
        string $path,
        array $body = [],
        array $params = [],
        array $headers = []
    ): ResponseInterface {
        $baseUrl = self::BASE_URLS[$this->mode];

        $req = $this->requestFactory
            ->createRequest($method, $baseUrl . $path)
            ->withHeader(
                'Authorization',
                "Basic " . base64_encode($this->clientId . ":" . $this->secret)
            )
            ->withHeader('Content-Type', 'application/json');

        if ($body) {
            $req = $req
                ->withBody($this->streamFactory->createStream(
                    json_encode($body)
                ));
        }

        if ($params) {
            $req = $req->withUri(
                $req->getUri()->withQuery(http_build_query($params))
            );
        }

        if ($headers) {
            foreach ($headers as $key => $value) {
                $req = $req->withHeader($key, $value);
            }
        }

        return $this->client->sendRequest($req);
    }
}
