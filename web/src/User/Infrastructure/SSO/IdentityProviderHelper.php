<?php

declare(strict_types=1);

namespace User\Infrastructure\SSO;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use InvalidArgumentException;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Message\UriInterface;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use User\Infrastructure\SSO\Exceptions\InvalidCodeException;

class IdentityProviderHelper
{
    public function __construct(
        private FederatedIdentityService $identities,
        private ClientInterface $client,
        private UriFactoryInterface $uriFactory,
        private RequestFactoryInterface $factory,
        private StreamFactoryInterface $streamFactory,
        private OAuthRedirectUriPolicy $redirects,
    ) {
    }

    /**
     * Generates the authentication URL for the specified identity provider.
     *
     * @param string $provider The identity provider name.
     * @param string $authUrl The authentication URL.
     * @param string $clientId The client ID.
     * @param string $scope The requested scope.
     * @return UriInterface The generated authentication URL.
     * @throws InvalidArgumentException If the input parameters are invalid.
     */
    public function generateAuthUrl(
        string $provider,
        string $authUrl,
        ?string $clientId,
        string $scope,
        OAuthTransaction $transaction,
        array $additionalParameters = [],
    ): UriInterface {
        if (
            $clientId === null
            || trim($clientId) === ''
            || $transaction->provider !== $provider
        ) {
            throw new InvalidArgumentException('Invalid OAuth authorization context.');
        }

        $uri = $this->uriFactory->createUri($authUrl);

        $parameters = array_merge($additionalParameters, [
            'client_id' => $clientId,
            'redirect_uri' => $this->redirects->forProvider($provider),
            'response_type' => 'code',
            'scope' => $scope,
            'state' => $transaction->state,
            'code_challenge' => $transaction->codeChallenge,
            'code_challenge_method' => 'S256',
        ]);
        if ($transaction->nonce !== null) {
            $parameters['nonce'] = $transaction->nonce;
        }

        $query = http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);

        return $uri->withQuery($query);
    }

    /**
     * Exchanges the authorization code for an access token from the identity
     * provider.
     *
     * @param string $provider The name of the identity provider.
     * @param string $tokenUrl The URL to exchange the code for an access token.
     * @param string $clientId The client ID for the application.
     * @param string $clientSecret The client secret for the application.
     * @param string $code The authorization code received from the identity
     * provider.
     * @param RequestMethod $method The HTTP request method to use for the token
     * exchange (default: POST).
     * @return OAuthTokenResponse The validated token endpoint response.
     * @throws InvalidArgumentException If the input parameters are invalid.
     * @throws ClientExceptionInterface If there is an error sending the HTTP
     * request.
     * @throws InvalidCodeException If the authorization code is invalid.
     * @throws RuntimeException If there is an error during the token exchange
     * process.
     */
    public function exchangeCode(
        string $provider,
        string $tokenUrl,
        ?string $clientId,
        ?string $clientSecret,
        string $code,
        OAuthTransaction $transaction,
        RequestMethod $method = RequestMethod::POST,
    ): OAuthTokenResponse {
        if (
            $clientId === null
            || trim($clientId) === ''
            || $clientSecret === null
            || trim($clientSecret) === ''
            || trim($code) === ''
            || $transaction->provider !== $provider
        ) {
            throw new InvalidCodeException($code);
        }

        $req = $this->factory->createRequest(
            $method->value,
            $tokenUrl
        );

        $payload = [
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'code' => $code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => $this->redirects->forProvider($provider),
            'code_verifier' => $transaction->codeVerifier,
        ];

        if ($method === RequestMethod::GET) {
            $req = $req->withUri(
                $req->getUri()->withQuery(http_build_query($payload))
            );
        } else {
            $req = $req
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withBody($this->streamFactory->createStream(
                    http_build_query($payload)
                ));
        }

        $res = $this->client->sendRequest(
            $req->withHeader('Accept', 'application/json')
        );

        if ($res->getStatusCode() !== StatusCode::OK->value) {
            throw new InvalidCodeException($code);
        }

        try {
            $data = json_decode(
                $res->getBody()->getContents(),
                false,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException $exception) {
            throw new InvalidCodeException($code, previous: $exception);
        }

        if (
            !is_object($data)
            || !isset($data->access_token)
            || !is_string($data->access_token)
            || trim($data->access_token) === ''
        ) {
            throw new InvalidCodeException($code);
        }

        $idToken = isset($data->id_token) && is_string($data->id_token)
            ? $data->id_token
            : null;

        return new OAuthTokenResponse($data->access_token, $idToken);
    }

    /**
     * Exchanges an authorization code using certificate/workload assertion
     * parameters supplied by a credential adapter. No static secret is
     * required by this path.
     *
     * @param array<string,string> $clientAuthentication
     */
    public function exchangeCodeWithClientAuthentication(
        string $provider,
        string $tokenUrl,
        string $clientId,
        array $clientAuthentication,
        string $code,
        OAuthTransaction $transaction,
    ): OAuthTokenResponse {
        if (
            trim($clientId) === ''
            || trim($code) === ''
            || $transaction->provider !== $provider
            || isset($clientAuthentication['client_secret'])
            || trim((string) ($clientAuthentication['client_assertion'] ?? '')) === ''
        ) {
            throw new InvalidCodeException($code);
        }

        $payload = array_merge($clientAuthentication, [
            'client_id' => $clientId,
            'code' => $code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => $this->redirects->forProvider($provider),
            'code_verifier' => $transaction->codeVerifier,
        ]);
        $request = $this->factory->createRequest(RequestMethod::POST->value, $tokenUrl)
            ->withHeader('Accept', 'application/json')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody($this->streamFactory->createStream(http_build_query($payload)));
        $response = $this->client->sendRequest($request);
        if ($response->getStatusCode() !== StatusCode::OK->value) {
            throw new InvalidCodeException($code);
        }

        try {
            $data = json_decode($response->getBody()->getContents(), false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidCodeException($code, previous: $exception);
        }
        if (!is_object($data) || !is_string($data->id_token ?? null) || trim($data->id_token) === '') {
            throw new InvalidCodeException($code);
        }

        return new OAuthTokenResponse('', $data->id_token);
    }

    /** @param array<string,mixed> $params */
    public function resolveUser(
        string $provider,
        FederatedIdentityProfile $profile,
        OAuthTransaction $transaction,
        array $params = [],
    ): UserEntity {
        return $this->identities->resolve(
            $provider,
            $profile,
            $transaction,
            $params,
        );
    }
}
