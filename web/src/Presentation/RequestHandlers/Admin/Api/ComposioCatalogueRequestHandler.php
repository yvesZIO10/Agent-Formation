<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api;

use Composio\Infrastructure\Http\ComposioToolkitDirectory;
use Easy\Http\Message\{RequestMethod, StatusCode};
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * Composio's catalogue for the administration: search the toolkits it
 * publishes, see the auth configurations already made for one, or have
 * Composio create its managed one. Opening a toolkit is still a save of
 * the Composio settings.
 */
#[Route('/composio/catalogue', RequestMethod::GET)]
#[Route('/composio/catalogue/[*:slug]/auth-configs', RequestMethod::GET)]
#[Route('/composio/catalogue/[*:slug]/auth-configs', RequestMethod::POST)]
final class ComposioCatalogueRequestHandler extends AdminApi implements RequestHandlerInterface
{
    public function __construct(private ComposioToolkitDirectory $directory) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $slug = $request->getAttribute('slug');
        $query = $request->getQueryParams();
        try {
            if (is_string($slug)) {
                if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $slug)) { return new JsonResponse(['code' => 'invalid_toolkit'], StatusCode::UNPROCESSABLE_ENTITY); }
                if ($request->getMethod() === 'POST') {
                    // The one write here: an auth configuration managed by Composio.
                    return new JsonResponse(['id' => $this->directory->createManagedAuthConfig($slug)], StatusCode::CREATED);
                }
                return new JsonResponse(['data' => $this->directory->authConfigs($slug)], headers: ['Cache-Control' => 'private, no-store']);
            }
            $page = $this->directory->search(
                is_string($query['q'] ?? null) ? $query['q'] : '',
                is_string($query['cursor'] ?? null) ? $query['cursor'] : null,
                is_string($query['category'] ?? null) ? $query['category'] : null,
            );
            return new JsonResponse($page, headers: ['Cache-Control' => 'private, no-store']);
        } catch (Throwable) {
            // Without a key, or with Composio down, the screen says so; the settings still save.
            return new JsonResponse(['code' => 'composio_unavailable'], StatusCode::BAD_GATEWAY);
        }
    }
}
