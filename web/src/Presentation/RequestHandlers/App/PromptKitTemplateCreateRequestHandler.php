<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Preset\Application\Services\OutputTemplateDataBuilder;
use Preset\Application\Services\PromptKitPlanService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/presets/new', method: RequestMethod::GET)]
class PromptKitTemplateCreateRequestHandler extends AppView implements RequestHandlerInterface
{
    public function __construct(
        private PromptKitPlanService $plans,
        private WorkspaceModelAccessService $modelAccess,
        #[Inject('option.features.writer.is_enabled')]
        private bool $isEnabled = false,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        if (!$this->isEnabled || !$this->plans->isEnabled($workspace)) {
            return new RedirectResponse('/app');
        }

        return new ViewResponse('/templates/app/promptkit-template-create.twig', [
            'recommended_model_services' => $this->modelAccess->getAccessibleServices(
                $workspace,
                'llm'
            ),
            'recommended_model_keys' => $this->modelAccess->getAccessibleKeys(
                $workspace,
                'llm'
            ),
            'workspace_templates_enabled' => $this->plans->allowsWorkspaceTemplates($workspace),
            'output_template_system_fields' => OutputTemplateDataBuilder::SYSTEM_FIELDS,
            'custom_templates_limit' => $this->plans->getCustomTemplatesLimit($workspace),
            'custom_templates_count' => $this->plans->countOwnedTemplates($workspace, $user),
        ]);
    }
}
