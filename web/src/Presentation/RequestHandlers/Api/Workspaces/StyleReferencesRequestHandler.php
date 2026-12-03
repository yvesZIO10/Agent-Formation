<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\FilmStyles;
use Agent\Infrastructure\MediaStore;
use Conversation\Application\StyleLibrary;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Serves the curated Style DNA reference gallery to the creator Inspiration page
 * so creators can preview motion aesthetics and inject any style into their own brief.
 */
#[Route(path: '/[uuid:id]/style-references', method: RequestMethod::GET)]
class StyleReferencesRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private StyleLibrary $styles,
        private FilmStyles $films,
        private MediaStore $store,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);

        return new JsonResponse([
            'data' => $this->styles->all(),
            'categories' => $this->styles->categories(),
            // The styles of the film studio (make_film), with their poster in public/images/film-styles/.
            'film_styles' => $this->films->all(),
            // The styles this company made with the studio and kept, before those of the library.
            'company_film_styles' => array_map(fn(array $s): array => [
                'slug' => $s['slug'],
                'name' => $s['name'],
                'base' => $s['base'],
                'poster_url' => $s['poster'] === null ? null : $this->store->getUrl($s['poster'], 3600),
            ], $this->films->ofCompany($workspace)),
        ]);
    }
}
