<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\PromptKit\Templates;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\PresetOutputTemplateResource;
use Presentation\Response\JsonResponse;
use Preset\Application\Commands\ReadPresetCommand;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Entities\PresetOutputTemplateEntity;
use Preset\Domain\Exceptions\PresetNotFoundException;
use Preset\Domain\Exceptions\PresetOutputTemplateNotFoundException;
use Preset\Domain\Repositories\PresetOutputTemplateRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Route(path: '/[uuid:id]/output-templates/[uuid:outputTemplateId]/default', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/output-templates/[uuid:outputTemplateId]/default', method: RequestMethod::POST)]
class SetDefaultOutputTemplateRequestHandler extends TemplateApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private PresetAccessControl $ac,
        private PresetOutputTemplateRepositoryInterface $repo,
        private EntityManagerInterface $em,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $preset = $this->readPreset((string) $request->getAttribute('id'));
        $this->ac->denyUnlessGranted(Permission::PRESET_EDIT, $user, $preset);

        $template = $this->readOutputTemplate((string) $request->getAttribute('outputTemplateId'));
        $this->assertBelongsToPreset($template, $preset);

        $preset->setDefaultOutputTemplate($template);
        $this->em->flush();

        return new JsonResponse(new PresetOutputTemplateResource($template));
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

    private function readOutputTemplate(string $id): PresetOutputTemplateEntity
    {
        try {
            return $this->repo->ofId(new Id($id));
        } catch (PresetOutputTemplateNotFoundException $th) {
            throw new NotFoundException(param: 'outputTemplateId', previous: $th);
        }
    }

    private function assertBelongsToPreset(
        PresetOutputTemplateEntity $template,
        PresetEntity $preset,
    ): void {
        if ($template->getPreset()->getId()->equals($preset->getId())) {
            return;
        }

        throw new HttpException(message: 'Output template not found.', statusCode: \Easy\Http\Message\StatusCode::NOT_FOUND);
    }
}
