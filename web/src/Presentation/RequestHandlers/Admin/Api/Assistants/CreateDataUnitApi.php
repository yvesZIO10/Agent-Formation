<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Assistants;

use Ai\Domain\ValueObjects\Visibility;
use Ai\Infrastructure\Exceptions\UnreadableDocumentException;
use Assistant\Application\Commands\AttachDataUnitCommand;
use Assistant\Domain\Exceptions\AssistantNotFoundException;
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
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Admin\Api\FileUnitResource;
use Presentation\Resources\Admin\Api\LinkUnitResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

#[Route(path: '/[uuid:id]/dataset', method: RequestMethod::POST)]
class CreateDataUnitApi extends AssistantsApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher
    ) {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);

        /** @var object{url?:string} */
        $payload = (object)$request->getParsedBody();

        $id = $request->getAttribute('id');

        $item = null;
        if (isset($request->getUploadedFiles()['file'])) {
            /** @var UploadedFileInterface */
            $item = $request->getUploadedFiles()['file'] ?? null;
        } elseif (property_exists($payload, 'url')) {
            $item = new Url($payload->url);
        }

        if (!$item) {
            throw new ValidationException(
                message: 'File or URL is required',
                param: 'file_or_url',
            );
        }

        $cmd = new CreateDataUnitCommand($item);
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
            $cmd = new AttachDataUnitCommand($id, $res);
            $this->dispatcher->dispatch($cmd);
        } catch (AssistantNotFoundException $th) {
            $cmd = new DeleteDataUnitCommand($res);
            $this->dispatcher->dispatch($cmd);

            throw new NotFoundException(
                param: 'id',
                previous: $th
            );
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
        $this->validator->validateRequest($req, [
            'file' => 'sometimes|uploaded_file',
            'url' => 'sometimes|url',
        ]);
    }
}
