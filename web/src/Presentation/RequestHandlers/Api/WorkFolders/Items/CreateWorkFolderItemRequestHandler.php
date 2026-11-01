<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Items;

use DateTime;
use DateTimeInterface;
use Throwable;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\WorkFolderItemResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderItemEntity;
use WorkFolder\Domain\Repositories\WorkFolderItemRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderItemType;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

#[Route(path: '/', method: RequestMethod::POST)]
class CreateWorkFolderItemRequestHandler extends WorkFolderItemsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderItemRepositoryInterface $items
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'type' => 'required|string|in:note,artifact',
            'title' => 'required|string',
            'body' => 'string',
            'is_done' => 'boolean',
            'due_at' => 'string',
            'metadata' => 'array',
        ]);

        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_EDIT);
        $this->assertProjectFolder($folder);

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $payload = (object) $request->getParsedBody();
        $item = new WorkFolderItemEntity(
            $folder,
            WorkFolderItemType::from($payload->type),
            $payload->title,
            $user
        );
        $item
            ->setBody(property_exists($payload, 'body') ? ($payload->body ?: null) : null)
            ->setIsDone((bool) ($payload->is_done ?? false))
            ->setDueAt($this->date(property_exists($payload, 'due_at') ? $payload->due_at : null))
            ->setMetadata(property_exists($payload, 'metadata') ? (array) $payload->metadata : null);

        $this->items->add($item)->flush();

        return new JsonResponse(new WorkFolderItemResource($item), StatusCode::CREATED);
    }

    private function assertProjectFolder(WorkFolderEntity $folder): void
    {
        if ($folder->getType() !== WorkFolderType::PROJECT) {
            throw new ValidationException('Memory items are only available inside project folders.', 'folder_id');
        }
    }

    private function date(mixed $value): ?DateTimeInterface
    {
        if (is_string($value)) {
            $value = trim($value);
        }

        if ($value === null || $value === '') {
            return null;
        }

        try {
            if (is_numeric($value)) {
                return new DateTime('@' . (string) (int) $value);
            }

            return new DateTime((string) $value);
        } catch (Throwable $th) {
            throw new ValidationException('Invalid date.', 'due_at', previous: $th);
        }
    }
}
