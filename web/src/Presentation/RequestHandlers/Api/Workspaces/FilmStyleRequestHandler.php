<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\FilmJobs;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * A film style the company made with the film studio is deleted for good: it leaves the gallery and the chat at once,
 * and the studio removes its files the next time it works for this company. The films made in it stay.
 */
#[Route(path: '/[uuid:id]/film-styles/[:slug]', method: RequestMethod::DELETE)]
class FilmStyleRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(private WorkspaceAccessControl $ac, private FilmJobs $films)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->films->deleteStyle($this->workspace($this->ac, $request), (string) $request->getAttribute('slug'))) {
            throw new NotFoundException(param: 'slug');
        }

        return new EmptyResponse(StatusCode::NO_CONTENT);
    }
}
