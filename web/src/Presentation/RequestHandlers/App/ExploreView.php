<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Explorer is V5's Community tab: the shared generations of the Image
 * studio (or the Video studio when Image is off), opened on that tab. The
 * route stays so links and bookmarks to /app/explore keep working.
 */
#[Route(path: '/explore', method: RequestMethod::GET)]
class ExploreView extends AppView implements RequestHandlerInterface
{
    public function __construct(
        #[Inject('option.features.imagine.is_enabled')]
        private bool $imagineEnabled = false,
        #[Inject('option.features.video.is_enabled')]
        private bool $videoEnabled = false,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->imagineEnabled) {
            return new RedirectResponse('/app/imagine?tab=community');
        }

        if ($this->videoEnabled) {
            return new RedirectResponse('/app/video?tab=community');
        }

        return new RedirectResponse('/app');
    }
}
