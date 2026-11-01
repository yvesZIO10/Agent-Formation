<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Preset\Application\Services\PromptKitPlanService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/presets/prompting-guide', method: RequestMethod::GET)]
class PromptKitPromptGuideRequestHandler extends AppView implements RequestHandlerInterface
{
    public function __construct(
        private PromptKitPlanService $plans,

        #[Inject('option.features.writer.is_enabled')]
        private bool $isEnabled = false,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        if (!$this->isEnabled || !$this->plans->isEnabled($workspace)) {
            return new RedirectResponse('/app');
        }

        return new ViewResponse('/templates/app/promptkit-template-guide.twig');
    }
}
