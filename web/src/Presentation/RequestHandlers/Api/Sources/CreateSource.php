<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Sources;

use Ai\Domain\ValueObjects\Visibility;
use Ai\Infrastructure\Exceptions\UnreadableDocumentException;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Dataset\Application\Commands\CreateDataUnitCommand;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Entities\FileUnitEntity;
use Dataset\Domain\Entities\LinkUnitEntity;
use Dataset\Domain\ValueObjects\Url;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\WebPageRetrievalException;
use Presentation\Resources\Api\FileUnitResource;
use Presentation\Resources\Api\LinkUnitResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/', method: RequestMethod::POST)]
class CreateSource extends SourcesApi implements RequestHandlerInterface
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

        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        /** @var object{url?:string} */
        $payload = (object)$request->getParsedBody();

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
        } catch (WebResearchRequestException $th) {
            throw new WebPageRetrievalException($th);
        }

        match (true) {
            $res instanceof FileUnitEntity
            => $resource = new FileUnitResource($res),

            $res instanceof LinkUnitEntity
            => $resource = new LinkUnitResource($res),

            default
            => $resource = [],
        };

        return new JsonResponse($resource);
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'file' => 'sometimes|uploaded_file|mimes:pdf,csv,json,txt,xml,doc,docx,odt,yml,yaml',
            'url' => 'sometimes|url',
        ]);
    }
}
