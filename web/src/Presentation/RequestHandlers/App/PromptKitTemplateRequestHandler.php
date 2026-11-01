<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Presentation\Resources\Api\PromptKitTemplateResource;
use Preset\Application\Commands\ReadPresetCommand;
use Preset\Application\Services\OutputTemplateDataBuilder;
use Preset\Application\Services\OutputTemplateInventoryBackfill;
use Preset\Application\Services\PromptKitPlanService;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Exceptions\PresetNotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/presets/[uuid:id]/edit', method: RequestMethod::GET)]
class PromptKitTemplateRequestHandler extends AppView implements RequestHandlerInterface
{
    public function __construct(
        private PromptKitPlanService $plans,
        private Dispatcher $dispatcher,
        private PresetAccessControl $ac,
        private WorkspaceModelAccessService $modelAccess,
        private OutputTemplateInventoryBackfill $backfill,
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

        $data = [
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
        ];

        $id = $request->getAttribute('id');

        try {
            /** @var PresetEntity $preset */
            $preset = $this->dispatcher->dispatch(new ReadPresetCommand($id));
        } catch (PresetNotFoundException) {
            return new RedirectResponse('/app/presets');
        }

        if (!$this->ac->isGranted(Permission::PRESET_EDIT, $user, $preset)) {
            return new RedirectResponse('/app/presets');
        }

        // Templates uploaded before the inventory existed are read once here,
        // so the screen can say what each of them asks for.
        $this->backfill->backfill($preset->getOutputTemplates());

        $data['promptkit_template'] = new PromptKitTemplateResource($preset, ['template', 'dataset', 'output_templates']);

        $model = $preset->getModel()->value;
        if ($model && !$this->modelAccess->isAccessible($workspace, $model, 'llm')) {
            $data['unavailable_recommended_model'] = $model;
        }

        return new ViewResponse('/templates/app/promptkit-template.twig', $data);
    }
}
