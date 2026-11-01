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
use Presentation\Response\JsonResponse;
use Preset\Application\Commands\ReadPresetCommand;
use Preset\Application\Services\OutputTemplateCleanupService;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Entities\PresetOutputTemplateEntity;
use Preset\Domain\Exceptions\PresetNotFoundException;
use Preset\Domain\Exceptions\PresetOutputTemplateNotFoundException;
use Preset\Domain\Repositories\PresetOutputTemplateRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Route(path: '/[uuid:id]/output-templates/[uuid:outputTemplateId]', method: RequestMethod::DELETE)]
class DeleteOutputTemplateRequestHandler extends TemplateApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private PresetAccessControl $ac,
        private PresetOutputTemplateRepositoryInterface $repo,
        private OutputTemplateCleanupService $cleanup,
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

        $replacement = null;
        if ($template->isDefault()) {
            foreach ($preset->getOutputTemplates() as $item) {
                if ($item->getId()->equals($template->getId())) {
                    continue;
                }

                $replacement = $item;
                break;
            }
        }

        $preset->removeOutputTemplate($template);

        if ($replacement) {
            $preset->setDefaultOutputTemplate($replacement);
        }

        $this->cleanup->remove($template);
        $this->em->flush();

        return new JsonResponse(['status' => 'ok']);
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
            return $this->repo->ofId(new \Shared\Domain\ValueObjects\Id($id));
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
