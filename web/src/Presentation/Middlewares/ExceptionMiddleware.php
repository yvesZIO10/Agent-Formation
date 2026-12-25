<?php

declare(strict_types=1);

namespace Presentation\Middlewares;

use Shared\Domain\ProviderNames;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Ai\Domain\Exceptions\AgentStoppedException;
use Billing\Domain\Exceptions\InsufficientCreditsException;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\StatusCode;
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
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;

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
                    'message' => $this->forCustomer($request, $this->translate($th->getMessage())),
                    'param' => $th->getParam()
                ],
                StatusCode::BAD_REQUEST
            );
        } catch (UnauthorizedException $th) {
            $path = $request->getUri()->getPath();

            if ($this->isApiRequest($request)) {
                return new JsonResponse(
                    [
                        'message' => $this->forCustomer($request, $this->translate($th->getMessage())),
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
        } catch (HttpException $th) {
            // Out of order: the customer reads a neutral sentence, the log keeps the true reason.
            if ($th->getCode() >= 500) {
                $this->logger->error('Request answered ' . $th->getCode(), [
                    'reason' => $th->getMessage(),
                    'code' => $th->errorCode,
                    'method' => $request->getMethod(),
                    'path' => $request->getUri()->getPath(),
                ]);
            }
            $payload = [
                'message' => $this->forCustomer($request, $this->translate($th->getMessage())),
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
        } catch (FeatureNotIncludedException $th) {
            return new JsonResponse([
                'code' => 'feature_not_included',
                'feature' => $th->feature,
                'required_tier' => $th->requiredTier,
                'message' => $this->forCustomer($request, $this->translate($th->getMessage())),
            ], StatusCode::FORBIDDEN);
        } catch (AgentStoppedException $th) {
            return new JsonResponse(['message' => $th->getMessage(), 'code' => 'agent_stopped', 'by' => $th->by], StatusCode::LOCKED);
        } catch (InsufficientCreditsException $th) {
            // Crédit unifié: the screens offer « Recharger » or « Demander une recharge » on this code.
            return new JsonResponse([
                'message' => $this->translate($th->getMessage()),
                'code' => $th->member ? 'member_credits_exhausted' : 'credits_exhausted',
                'needed' => $th->needed,
                'available' => $th->available,
            ], StatusCode::PAYMENT_REQUIRED);
        } catch (WorkspaceNotFoundException $th) {
            return new JsonResponse(
                [
                    'message' => $this->translate('Resource not found.'),
                ],
                StatusCode::NOT_FOUND
            );
        } catch (InvalidValueException $th) {
            return new JsonResponse(
                [
                    'message' => $this->forCustomer($request, $this->translate($th->getMessage()))
                ],
                StatusCode::BAD_REQUEST
            );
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
                        'message' => $this->translate('An unexpected error occurred! Please try again later!'),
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

    /**
     * Messages are written in English and read in the person's language.
     * `__()` only exists once LocaleMiddleware has run.
     */
    private function translate(string $message): string
    {
        return $message !== '' && function_exists('__') ? __($message) : $message;
    }

    private function unexpectedErrorPage(string $correlationId): string
    {
        $id = htmlspecialchars($correlationId, ENT_QUOTES, 'UTF-8');
        $title = $this->translate('DemoBox — Something went wrong');
        $heading = $this->translate('Something went wrong on our side');
        $body = $this->translate('It’s not related to anything you did. Your data is safe. Try again in a moment; if it happens again, the team is notified.');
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

    /** A customer never reads the name of a supplier of the platform (07/12); the back office does. */
    private function forCustomer(ServerRequestInterface $request, string $message): string
    {
        return str_starts_with($request->getUri()->getPath(), '/admin') ? $message : ProviderNames::hide($message);
    }

    private function isApiRequest(ServerRequestInterface $request): bool
    {
        $path = $request->getUri()->getPath();

        return str_starts_with($path, '/api')
            || str_starts_with($path, '/admin/api');
    }
}
