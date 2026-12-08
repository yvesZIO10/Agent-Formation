<?php

declare(strict_types=1);

namespace User\Infrastructure\SSO;

use Easy\Http\Message\StatusCode;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Throwable;
use User\Infrastructure\SSO\Exceptions\InvalidOAuthTransactionException;

final class OidcTokenVerifier implements OidcTokenVerifierInterface
{
    private const PROVIDERS = [
        'google' => [
            'jwks' => 'https://www.googleapis.com/oauth2/v3/certs',
            'issuers' => ['accounts.google.com', 'https://accounts.google.com'],
        ],
        'linkedin' => [
            'jwks' => 'https://www.linkedin.com/oauth/openid/jwks',
            'issuers' => ['https://www.linkedin.com/oauth'],
        ],
        'microsoft' => [
            'jwks' => 'https://login.microsoftonline.com/common/discovery/v2.0/keys',
            'issuers' => [],
        ],
    ];

    public function __construct(
        private ClientInterface $client,
        private RequestFactoryInterface $requestFactory,
    ) {
    }

    public function verify(
        string $provider,
        string $idToken,
        string $clientId,
        string $expectedNonce,
    ): OidcClaims {
        try {
            if (
                !isset(self::PROVIDERS[$provider])
                || $idToken === ''
                || $clientId === ''
                || $expectedNonce === ''
            ) {
                throw new \UnexpectedValueException('Invalid OIDC verification context.');
            }

            $segments = explode('.', $idToken);
            if (count($segments) !== 3) {
                throw new \UnexpectedValueException('Malformed ID token.');
            }
            $header = json_decode(
                JWT::urlsafeB64Decode($segments[0]),
                false,
                512,
                JSON_THROW_ON_ERROR
            );
            if (
                !is_object($header)
                || ($header->alg ?? null) !== 'RS256'
                || !isset($header->kid)
                || !is_string($header->kid)
            ) {
                throw new \UnexpectedValueException('Unsupported ID token header.');
            }

            $config = self::PROVIDERS[$provider];
            $response = $this->client->sendRequest(
                $this->requestFactory->createRequest('GET', $config['jwks'])
                    ->withHeader('Accept', 'application/json')
            );
            if ($response->getStatusCode() !== StatusCode::OK->value) {
                throw new \UnexpectedValueException('OIDC key set is unavailable.');
            }
            $jwks = json_decode(
                $response->getBody()->getContents(),
                true,
                512,
                JSON_THROW_ON_ERROR
            );
            if (!is_array($jwks)) {
                throw new \UnexpectedValueException('OIDC key set is invalid.');
            }

            $claims = JWT::decode($idToken, JWK::parseKeySet($jwks, 'RS256'));
            if (!isset($claims->iss) || !is_string($claims->iss)) {
                throw new \UnexpectedValueException('Invalid ID token issuer.');
            }
            if ($provider === 'microsoft') {
                $tid = isset($claims->tid) && is_string($claims->tid) ? $claims->tid : '';
                if (
                    preg_match('/\A[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/', $tid) !== 1
                    || !hash_equals("https://login.microsoftonline.com/{$tid}/v2.0", $claims->iss)
                ) {
                    throw new \UnexpectedValueException('Invalid Microsoft Entra ID issuer or tenant.');
                }
            } elseif (!in_array($claims->iss, $config['issuers'], true)) {
                throw new \UnexpectedValueException('Invalid ID token issuer.');
            }

            $audiences = is_array($claims->aud ?? null)
                ? $claims->aud
                : [$claims->aud ?? null];
            if (!in_array($clientId, $audiences, true)) {
                throw new \UnexpectedValueException('Invalid ID token audience.');
            }
            if (
                count($audiences) > 1
                && (!isset($claims->azp) || !hash_equals($clientId, (string) $claims->azp))
            ) {
                throw new \UnexpectedValueException('Invalid authorized party.');
            }
            if (
                !isset($claims->nonce)
                || !is_string($claims->nonce)
                || !hash_equals($expectedNonce, $claims->nonce)
            ) {
                throw new \UnexpectedValueException('Invalid ID token nonce.');
            }
            if (
                !isset($claims->sub, $claims->exp, $claims->iat)
                || !is_string($claims->sub)
                || $claims->sub === ''
                || strlen($claims->sub) > 255
                || !is_numeric($claims->exp)
                || !is_numeric($claims->iat)
            ) {
                throw new \UnexpectedValueException('Required ID token claims are missing.');
            }

            return new OidcClaims($claims->sub, $claims);
        } catch (Throwable $exception) {
            throw new InvalidOAuthTransactionException(
                'OIDC token verification failed.',
                0,
                $exception
            );
        }
    }
}
