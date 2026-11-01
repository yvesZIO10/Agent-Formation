<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Items;

use DateTime;
use DateTimeInterface;
use Throwable;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\WorkFolderItemResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Exceptions\WorkFolderItemNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderItemRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderItemType;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]', method: RequestMethod::POST)]
class UpdateWorkFolderItemRequestHandler extends WorkFolderItemsApi implements RequestHandlerInterface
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
            'type' => 'string|in:note,task,artifact',
            'title' => 'string',
            'body' => 'string',
            'is_done' => 'boolean',
            'due_at' => 'string',
            'metadata' => 'array',
        ]);

        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_EDIT);
        $this->assertProjectFolder($folder);

        try {
            $item = $this->items->ofId(new Id((string) $request->getAttribute('id')));
        } catch (WorkFolderItemNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        if (!$item->getFolder()->getId()->equals($folder->getId())) {
            throw new NotFoundException(param: 'id');
        }

        $payload = (object) $request->getParsedBody();

        if (property_exists($payload, 'type') && $payload->type) {
            $item->setType(WorkFolderItemType::from($payload->type));
        }

        if (property_exists($payload, 'title') && $payload->title) {
            $item->setTitle($payload->title);
        }

        if (property_exists($payload, 'body')) {
            $item->setBody($payload->body ?: null);
        }

        if (property_exists($payload, 'is_done')) {
            $item->setIsDone((bool) $payload->is_done);
        }

        if (property_exists($payload, 'due_at')) {
            $item->setDueAt($this->date($payload->due_at));
        }

        if (property_exists($payload, 'metadata')) {
            $item->setMetadata((array) $payload->metadata);
        }

        $this->items->flush();

        return new JsonResponse(new WorkFolderItemResource($item));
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
