<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/library/[documents|images|videos|transcriptions|speeches|conversations|isolated-voices|classifications|compositions|artifacts:view]?', method: RequestMethod::GET)]
class LibraryView extends AppView implements
    RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $view = $request->getAttribute('view') ?? 'index';

        // The trash (e22) exists where a deletion goes there: in enforce mode.
        $trashEnabled = \Access\Domain\ValueObjects\AccessPolicyMode::current() === \Access\Domain\ValueObjects\AccessPolicyMode::ENFORCE;

        return new ViewResponse(
            '/templates/app/library/' . $view . '.twig',
            [
                'trash_enabled' => $trashEnabled,
                'trash' => $trashEnabled && filter_var($request->getQueryParams()['trash'] ?? false, FILTER_VALIDATE_BOOL),
            ]
        );
    }
}
