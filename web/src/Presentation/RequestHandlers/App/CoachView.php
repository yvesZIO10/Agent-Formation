<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Easy\Container\Attributes\Inject;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\Progression\AuthorizesProgressionAccess;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Http\Message\ResponseInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;

#[Route(path: '/coach', method: RequestMethod::GET)]
class CoachView extends AppView implements
    RequestHandlerInterface
{
    use AuthorizesProgressionAccess;

    public function __construct(
        #[Inject('option.features.coach.is_enabled')]
        private bool $isCoachEnabled = true
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isCoachEnabled) {
            return new RedirectResponse('/app');
        }

        $this->denyUnlessProgressionGranted(Permission::PROGRESSION_READ, $request);

        return new ViewResponse(
            '/templates/app/coach.twig'
        );
    }
}
