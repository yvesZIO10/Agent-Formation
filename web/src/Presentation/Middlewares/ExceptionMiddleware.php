<?php

declare(strict_types=1);

namespace Presentation\Middlewares;

use Ai\Domain\Exceptions\InsufficientCreditsException;
use Billing\Domain\Exceptions\UsageLimitException;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\StatusCode;
use Microsoft\Application\Graph\GraphClientException;
use Rag\Infrastructure\Pinecone\PineconeClientException;
use Presentation\Cookies\UserCookie;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\UnauthorizedException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Presentation\Response\EmptyResponse;
use Presentation\Response\HtmlResponse;
use Presentation\Response\JsonResponse;
use Presentation\Response\RedirectResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\UriFactoryInterface;
use Shared\Domain\Exceptions\InvalidValueException;

class ExceptionMiddleware implements MiddlewareInterface
{
    public function __construct(
        private UriFactoryInterface $uriFactory,
        private LoggerInterface $logger,
        #[Inject('config.enable_debugging')]
        private bool $enableDebugging = true,
    ) {
    }

    /** @inheritDoc */
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        try {
            return $handler->handle($request);
        } catch (ValidationException $th) {
            return new JsonResponse(
                [
                    'code' => $th->getCode(),
                    'message' => $th->getMessage(),
                    'param' => $th->getParam()
                ],
                StatusCode::BAD_REQUEST
            );
        } catch (UnauthorizedException $th) {
            $path = $request->getUri()->getPath();

            if ($this->isApiRequest($request)) {
                return new JsonResponse(
                    [
                        'message' => $th->getMessage(),
                        'param' => $th->param
                    ],
                    $th->statusCode
                );
            }

            $uri = $this->uriFactory->createUri('/login');

            // Set redirect query string with full path including query parameters
            $query = $request->getUri()->getQuery();

            if ($path && $path !== '/') {
                $redirectPath = $path;

                if ($query) {
                    $redirectPath .= '?' . $query;
                }

                $uri = $uri->withQuery('redirect=' . urlencode($redirectPath));
            }

            $resp = new RedirectResponse($uri);
            $cookie = UserCookie::createFromRequest($request);
            if ($cookie) {
                $resp = $resp->withAddedHeader(
                    'Set-Cookie',
                    $cookie->toHeaderValue(true)
                );
            }

            return $resp;
        } catch (\Ai\Domain\Exceptions\ContentRefusedException $th) {
            // g02: a forbidden request, refused before any provider saw it.
            return new JsonResponse(['code' => 'content_refused', 'message' => $th->getMessage()], StatusCode::UNPROCESSABLE_ENTITY);
        } catch (\Ai\Domain\Exceptions\ModelNotAccessibleException $th) {
            // Plan, admin switch or missing tariff (g01): said plainly, not as an unexpected error.
            return new JsonResponse(['code' => 'model_unavailable', 'message' => $th->getMessage()], StatusCode::FORBIDDEN);
        } catch (UsageLimitException) {
            return new JsonResponse(
                [
                    'code' => 'usage_limit_reached',
                    'message' => $this->translate('The usage limit for this period has been reached.'),
                ],
                StatusCode::FORBIDDEN
            );
        } catch (InsufficientCreditsException $th) {
            return new JsonResponse(
                [
                    'code' => 'insufficient_credits',
                    // Jamais le message brut de l'exception : un texte stable,
                    // enrichi des chiffres quand la facturation les connaît.
                    'message' => $this->creditsMessage($th),
                    'required' => $th->required,
                    'available' => $th->available,
                ],
                StatusCode::FORBIDDEN
            );
        } catch (HttpException $th) {
            $payload = [
                'message' => $this->translate($th->getMessage()),
                'param' => $th->param,
            ];
            if ($th->errorCode !== null) {
                $payload['code'] = $th->errorCode;
            }
            foreach ($th->details as $key => $value) {
                if (!array_key_exists($key, $payload)) {
                    $payload[$key] = $value;
                }
            }

            return new JsonResponse($payload, $th->statusCode);
        } catch (InvalidValueException $th) {
            return new JsonResponse(
                [
                    'message' => $th->getMessage()
                ],
                StatusCode::BAD_REQUEST
            );
        } catch (GraphClientException $th) {
            $correlationId = $this->correlationId($request);
            $this->logger->warning('Microsoft Graph request rejected', [
                'code' => $th->publicCode,
                'status' => $th->httpStatus,
                'method' => $request->getMethod(),
                'path' => $request->getUri()->getPath(),
                'correlation_id' => $correlationId,
            ]);

            return new JsonResponse([
                'code' => $th->publicCode,
                'message' => $th->getMessage(),
                'correlation_id' => $correlationId,
            ], StatusCode::tryFrom($th->httpStatus ?? 502) ?? StatusCode::BAD_GATEWAY);
        } catch (PineconeClientException $th) {
            $correlationId = $this->correlationId($request);
            $this->logger->warning('Pinecone request rejected', [
                'code' => $th->safeCode,
                'status' => $th->httpStatus,
                'method' => $request->getMethod(),
                'path' => $request->getUri()->getPath(),
                'correlation_id' => $correlationId,
            ]);

            return new JsonResponse([
                'code' => $th->safeCode,
                'message' => $this->pineconeMessage($th->safeCode),
                'correlation_id' => $correlationId,
            ], $this->pineconeStatus($th));
        } catch (\Throwable $th) {
            $correlationId = $this->correlationId($request);
            $this->logger->error('Unhandled request exception', [
                'exception' => $th,
                'type' => get_debug_type($th),
                'method' => $request->getMethod(),
                'path' => $request->getUri()->getPath(),
                'correlation_id' => $correlationId,
                'debug_enabled' => $this->enableDebugging,
            ]);

            if ($this->isApiRequest($request)) {
                $response = new JsonResponse(
                    [
                        'code' => 'unexpected_error',
                        'message' => 'An unexpected error occurred! Please try again later!',
                        'correlation_id' => $correlationId,
                    ],
                    StatusCode::INTERNAL_SERVER_ERROR
                );

                return $response->withHeader(
                    'X-Correlation-Id',
                    $correlationId
                );
            }

            // Exigence 10 : une page qui explique, plutôt qu'une page blanche.
            return (new HtmlResponse(
                $this->unexpectedErrorPage($correlationId),
                StatusCode::INTERNAL_SERVER_ERROR
            ))->withHeader('X-Correlation-Id', $correlationId);
        }
    }

    /** Exigence 10 : combien il en faut, combien il en reste, comment en obtenir. */
    /**
     * Messages are written in English and read in the person's language.
     * `__()` only exists once LocaleMiddleware has run.
     */
    private function translate(string $message): string
    {
        return $message !== '' && function_exists('__') ? __($message) : $message;
    }

    private function creditsMessage(InsufficientCreditsException $th): string
    {
        if ($th->required === null) {
            return $this->translate('Not enough credits for this operation.');
        }

        $format = fn(float $value): string => rtrim(rtrim(number_format($value, 2, ',', ' '), '0'), ',');

        if ($th->available === null) {
            return strtr(
                $this->translate('This generation needs :required credits. Top up from Billing to continue.'),
                [':required' => $format($th->required)],
            );
        }

        return strtr(
            $this->translate('This generation needs :required credits; you have :available left. Top up from Billing to continue.'),
            [
                ':required' => $format($th->required),
                ':available' => $format(max(0.0, $th->available)),
            ],
        );
    }

    private function unexpectedErrorPage(string $correlationId): string
    {
        $id = htmlspecialchars($correlationId, ENT_QUOTES, 'UTF-8');
        $title = $this->translate('Avatawork — Something went wrong');
        $heading = $this->translate('Something went wrong on our side');
        $body = $this->translate('It’s not related to anything you did. Your creations and credits are safe. Try again in a moment; if it happens again, the Avatawork team is notified.');
        $home = $this->translate('Back to home');
        $reference = strtr($this->translate('Reference: :id'), [':id' => $id]);

        return <<<HTML
        <!doctype html>
        <html lang="fr">
        <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>{$title}</title>
            <style>
                body { margin: 0; min-height: 100vh; display: grid; place-items: center; font: 16px/1.5 system-ui, sans-serif; background: #0f172a; color: #e2e8f0; }
                main { width: min(34rem, calc(100% - 3rem)); padding: 2rem; border: 1px solid #334155; border-radius: 1rem; background: #111827; box-shadow: 0 1rem 3rem rgba(0,0,0,.3); }
                h1 { margin-top: 0; font-size: 1.5rem; }
                p { color: #cbd5e1; }
                a { color: #e2e8f0; }
                small { color: #94a3b8; }
            </style>
        </head>
        <body>
        <main>
            <h1>{$heading}</h1>
            <p>{$body}</p>
            <p><a href="/app">{$home}</a></p>
            <small>{$reference}</small>
        </main>
        </body>
        </html>
        HTML;
    }

    private function pineconeStatus(PineconeClientException $error): StatusCode
    {
        return match ($error->safeCode) {
            'PINECONE_CREDENTIAL_INVALID', 'PINECONE_PERMISSION_DENIED' => StatusCode::FORBIDDEN,
            'PINECONE_THROTTLED', 'PINECONE_TIMEOUT', 'PINECONE_UNAVAILABLE',
            'PINECONE_UNKNOWN_OUTCOME', 'PINECONE_CIRCUIT_OPEN' => StatusCode::BAD_GATEWAY,
            default => StatusCode::UNPROCESSABLE_ENTITY,
        };
    }

    private function pineconeMessage(string $code): string
    {
        return $this->translate(match ($code) {
            'PINECONE_CREDENTIAL_INVALID' => 'Pinecone rejects the configured key. Check the dedicated key in the server secret, then run the test again.',
            'PINECONE_PERMISSION_DENIED' => 'The Pinecone key doesn’t have the permissions this Assistant needs.',
            'PINECONE_THROTTLED' => 'Pinecone is temporarily rate-limiting requests. Wait a moment, then try again.',
            'PINECONE_TIMEOUT', 'PINECONE_UNAVAILABLE' => 'Pinecone is briefly unreachable from this environment. Try again in a few moments.',
            'PINECONE_UNKNOWN_OUTCOME' => 'The connection to Pinecone was cut before the response. '
                . 'The remote state will be checked before any new write.',
            'PINECONE_CIRCUIT_OPEN' => 'Avatawork temporarily paused Pinecone calls after several failures. Try again later.',
            'PINECONE_ENVIRONMENT_DISABLED' => 'Pinecone isn’t loaded in this local backend. Rerun the smoke test from its PowerShell window, then try again.',
            'PINECONE_REGION_UNAVAILABLE' => 'The requested European region isn’t available for this Pinecone organization. Check the plan and the residency selected in Pinecone.',
            'PINECONE_PLAN_REQUIRED' => 'The current Pinecone plan doesn’t allow this creation. Check the Pinecone organization’s plan.',
            'PINECONE_QUOTA_REACHED' => 'This project’s Pinecone limit has been reached. Free up capacity or adjust the plan before trying again.',
            'PINECONE_API_VERSION_UNSUPPORTED' => 'The configured Pinecone API version isn’t accepted by this organization.',
            'PINECONE_ASSISTANT_CONFIGURATION_INVALID', 'PINECONE_REQUEST_INVALID' => 'The configuration sent to Pinecone isn’t accepted. Avatawork sent no secret and no document content.',
            'PINECONE_CLASSIFICATION_HOLD' => 'This document can’t be sent to Pinecone with its current classification.',
            'PINECONE_FILE_TOO_LARGE' => 'This document exceeds the size Pinecone accepts.',
            'PINECONE_FILE_UNSUPPORTED' => 'Pinecone doesn’t accept this document’s format.',
            default => 'Pinecone refused to prepare the Assistant. Check the Pinecone configuration, then try again.',
        });
    }

    private function correlationId(ServerRequestInterface $request): string
    {
        $candidate = trim($request->getHeaderLine('X-Request-Id'));
        if (
            $candidate !== ''
            && preg_match(
                '/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,63}\z/D',
                $candidate
            ) === 1
        ) {
            return $candidate;
        }

        return bin2hex(random_bytes(16));
    }

    private function isApiRequest(ServerRequestInterface $request): bool
    {
        $path = $request->getUri()->getPath();

        return str_starts_with($path, '/api')
            || str_starts_with($path, '/admin/api');
    }
}
