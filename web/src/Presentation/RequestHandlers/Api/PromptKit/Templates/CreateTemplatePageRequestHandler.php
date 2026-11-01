<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\PromptKit\Templates;

use Ai\Infrastructure\Exceptions\UnreadableDocumentException;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Entities\LinkUnitEntity;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\WebPageRetrievalException;
use Presentation\Resources\Api\LinkUnitResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Preset\Application\Commands\CreatePresetDataUnitCommand;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:id]/pages', method: RequestMethod::POST)]
class CreateTemplatePageRequestHandler extends TemplateApi implements RequestHandlerInterface
{
    public function __construct(
        private PresetAccessControl $ac,
        private Validator $validator,
        private Dispatcher $dispatcher,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        $payload = (object) $this->payload($request);

        $cmd = new CreatePresetDataUnitCommand($request->getAttribute('id'));
        $cmd->workspace = $workspace;
        $cmd->setUrl($payload->url);

        try {
            /** @var AbstractDataUnitEntity */
            $unit = $this->dispatcher->dispatch($cmd);
        } catch (UnreadableDocumentException $th) {
            throw new HttpException(
                message: 'The document could not be read.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                previous: $th,
                errorCode: 'unreadable_document',
            );
        } catch (WebResearchRequestException $th) {
            throw new WebPageRetrievalException($th);
        }

        return new JsonResponse(
            $unit instanceof LinkUnitEntity ? new LinkUnitResource($unit) : []
        );
    }

    private function validateRequest(ServerRequestInterface $request): void
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $this->ac->denyUnlessGranted(Permission::PRESET_EDIT, $user, $request->getAttribute('id'));

        $this->validator->validateRequest($request, [
            'url' => 'required|url',
        ]);
    }
}
