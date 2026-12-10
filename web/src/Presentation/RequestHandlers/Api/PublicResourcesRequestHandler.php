<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Learning\Application\Webinars;
use Presentation\Content\SiteResources;
use Presentation\RequestHandlers\AbstractRequestHandler;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Lightweight public JSON endpoint for client-side SPA navigation between `/aide`, `/guides`,
 * `/nouveautes`, `/webinaires` and individual articles (`/aide/:slug`, `/guides/:slug`), so
 * visitors never suffer full-page document reloads when browsing the showcase.
 */
#[Route(path: '/api/public/resources', method: RequestMethod::GET)]
class PublicResourcesRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private SiteResources $resources,
        private Webinars $webinars,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $q = $request->getQueryParams();
        $section = (string) ($q['section'] ?? '');
        $slug = is_string($q['slug'] ?? null) && $q['slug'] !== '' ? $q['slug'] : null;

        if (!in_array($section, ['aide', 'guides', 'nouveautes', 'webinaires'], true)) {
            return new JsonResponse(
                ['section' => $section, 'items' => [], 'article' => null, 'missing' => true],
                StatusCode::NOT_FOUND,
                ['Cache-Control' => 'no-store'],
            );
        }

        $items = $section === 'webinaires'
            ? $this->webinars->listedPublic()
            : array_map(
                static fn(array $i): array => array_diff_key($i, $section === 'nouveautes' ? [] : ['content' => true]),
                $this->resources->all($section),
            );

        $article = null;
        if ($slug !== null && in_array($section, ['aide', 'guides'], true)) {
            $article = $this->resources->one($section, $slug);
            if ($article === null) {
                return new JsonResponse(
                    ['section' => $section, 'items' => [], 'article' => null, 'missing' => true],
                    StatusCode::NOT_FOUND,
                    ['Cache-Control' => 'no-store'],
                );
            }
        }

        return new JsonResponse(
            ['section' => $section, 'items' => $items, 'article' => $article, 'missing' => false],
            StatusCode::OK,
            ['Cache-Control' => 'public, max-age=60, stale-while-revalidate=300'],
        );
    }
}
