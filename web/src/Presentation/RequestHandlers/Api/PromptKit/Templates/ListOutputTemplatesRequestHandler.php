<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\PromptKit\Templates;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\PresetOutputTemplateResource;
use Presentation\Response\JsonResponse;
use Preset\Application\Commands\ReadPresetCommand;
use Preset\Application\Services\OutputTemplateInventoryBackfill;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Exceptions\PresetNotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Route(path: '/[uuid:id]/output-templates', method: RequestMethod::GET)]
class ListOutputTemplatesRequestHandler extends TemplateApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private PresetAccessControl $ac,
        private OutputTemplateInventoryBackfill $backfill,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $preset = $this->readPreset((string) $request->getAttribute('id'));

        $this->ac->denyUnlessGranted(Permission::PRESET_USE, $user, $preset);

        $templates = iterator_to_array($preset->getOutputTemplates(), false);
        $this->backfill->backfill($templates);

        return new JsonResponse([
            'object' => 'preset_output_template_list',
            'data' => array_values(array_map(
                static fn($template): PresetOutputTemplateResource => new PresetOutputTemplateResource($template),
                $templates
            )),
        ]);
    }

    private function readPreset(string $id): PresetEntity
    {
        try {
            /** @var PresetEntity */
            return $this->dispatcher->dispatch(new ReadPresetCommand($id));
        } catch (PresetNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }
    }
}
