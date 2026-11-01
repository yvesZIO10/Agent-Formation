<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Assistants;

use Ai\Domain\ValueObjects\Visibility;
use Ai\Infrastructure\Exceptions\UnreadableDocumentException;
use Assistant\Application\Commands\AttachDataUnitCommand;
use Dataset\Application\Commands\CreateDataUnitCommand;
use Dataset\Application\Commands\DeleteDataUnitCommand;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Entities\FileUnitEntity;
use Dataset\Domain\Entities\LinkUnitEntity;
use Dataset\Domain\ValueObjects\Url;
use Easy\Http\Message\StatusCode;
use Presentation\AccessControls\AssistantAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\HttpException;
use Presentation\Resources\Api\FileUnitResource;
use Presentation\Resources\Api\LinkUnitResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Throwable;

#[Route(path: '/[uuid:id]/dataset', method: RequestMethod::POST)]
class CreateDataUnitApi extends AssistantApi implements
    RequestHandlerInterface
{
    public function __construct(
        private AssistantAccessControl $ac,
        private Validator $validator,
        private Dispatcher $dispatcher
    ) {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);

        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        /** @var object{url?:string} */
        $payload = (object)$request->getParsedBody();

        $id = (string) $request->getAttribute('id');

        /** @var UploadedFileInterface */
        $file = $request->getUploadedFiles()['file'] ?? null;
        $item = $file ?: (property_exists($payload, 'url')
            ? new Url($payload->url)
            : null);

        if ($item === null) {
            throw new ValidationException(
                'File or URL is required',
                'file_or_url'
            );
        }

        $cmd = new CreateDataUnitCommand($item);
        $cmd->workspace = $workspace;
        $cmd->user = $user;
        $cmd->visibility = Visibility::PRIVATE;

        try {
            /** @var AbstractDataUnitEntity */
            $res = $this->dispatcher->dispatch($cmd);
        } catch (UnreadableDocumentException $th) {
            throw new HttpException(
                message: 'The document could not be read.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                previous: $th,
                errorCode: 'unreadable_document',
            );
        }

        try {
            $this->dispatcher->dispatch(new AttachDataUnitCommand($id, $res));
        } catch (Throwable $error) {
            try {
                $this->dispatcher->dispatch(new DeleteDataUnitCommand($res));
            } catch (Throwable) {
                // Preserve the original attachment error.
            }
            throw $error;
        }

        match (true) {
            $res instanceof FileUnitEntity => $resource = new FileUnitResource($res),
            $res instanceof LinkUnitEntity => $resource = new LinkUnitResource($res),
            default => $resource = [],
        };

        return new JsonResponse($resource);
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        /** @var UserEntity */
        $user = $req->getAttribute(UserEntity::class);

        $this->ac->denyUnlessGranted(
            Permission::ASSISTANT_EDIT,
            $user,
            $req->getAttribute('id')
        );

        $this->validator->validateRequest($req, [
            'file' => 'sometimes|uploaded_file|mimes:pdf,csv,json,txt,xml,doc,docx,odt,yml,yaml',
            'url' => 'sometimes|url',
        ]);
    }
}
