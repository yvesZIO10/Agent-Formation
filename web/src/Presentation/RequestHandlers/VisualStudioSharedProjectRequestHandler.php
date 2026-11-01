<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ViewMiddleware;
use Presentation\Resources\Api\VisualStudioSharedProjectResource;
use Presentation\Response\JsonResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use VisualStudio\Domain\Exceptions\VisualStudioProjectNotFoundException;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;

#[Middleware(ViewMiddleware::class)]
#[Route(path: '/visual-studio/shared/[uuid:id]/[*:token]', method: RequestMethod::GET)]
class VisualStudioSharedProjectRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private VisualStudioProjectRepositoryInterface $projects
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $project = $this->projects->ofId(new Id((string) $request->getAttribute('id')));
        } catch (VisualStudioProjectNotFoundException) {
            return $this->notFound($request);
        }

        // Un canva à la corbeille ou archivé ne se partage plus, même avec un bon jeton.
        if ($project->getStatus() !== VisualStudioProjectEntity::STATUS_ACTIVE || $project->isTrashed()) {
            return $this->notFound($request);
        }

        $metadata = $project->getMetadata() ?? [];
        $share = is_array($metadata['read_only_share'] ?? null)
            ? $metadata['read_only_share']
            : [];
        $token = (string) $request->getAttribute('token');
        $expected = is_string($share['token'] ?? null) ? $share['token'] : '';

        if (($share['enabled'] ?? false) !== true || $expected === '' || !hash_equals($expected, $token)) {
            return $this->notFound($request);
        }

        $resource = new VisualStudioSharedProjectResource($project);
        $params = $request->getQueryParams();

        if (($params['format'] ?? '') === 'json') {
            return new JsonResponse(
                $resource,
                StatusCode::OK,
                self::PUBLIC_HEADERS
            );
        }

        return new ViewResponse(
            '/templates/visual-studio-shared.twig',
            [
                'project' => $resource,
                'title' => $project->getTitle(),
                'snapshot_url' => sprintf(
                    '/visual-studio/shared/%s/%s?format=json',
                    (string) $project->getId(),
                    $token
                ),
            ],
            StatusCode::OK,
            self::PUBLIC_HEADERS
        );
    }

    /** Jamais en cache, jamais indexé, et le jeton de l'URL ne part pas en Referer. */
    private const PUBLIC_HEADERS = [
        'Cache-Control' => 'no-store',
        'X-Robots-Tag' => 'noindex, nofollow',
        'Referrer-Policy' => 'no-referrer',
    ];

    private function notFound(ServerRequestInterface $request): ResponseInterface
    {
        if (($request->getQueryParams()['format'] ?? '') === 'json') {
            return new JsonResponse(
                ['error' => __('Shared canvas not found.')],
                StatusCode::NOT_FOUND,
                self::PUBLIC_HEADERS
            );
        }

        return new ViewResponse('templates/404.twig', status: StatusCode::NOT_FOUND, headers: self::PUBLIC_HEADERS);
    }
}
