<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Tasks;

use Access\Application\Services\WorkFolderLinkAccessService;
use Access\Domain\ValueObjects\LinkShareMode;
use Access\Infrastructure\AccessResourceResolver;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Assistant\Domain\Repositories\AssistantRepositoryInterface;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\WorkFolders\ValidatesWorkFolderLinkTarget;
use Presentation\Resources\Api\WorkFolderLinkResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;

#[Route(path: '/[uuid:id]/links', method: RequestMethod::POST)]
class CreateWorkFolderTaskLinkRequestHandler extends WorkFolderTaskObjectsApi implements RequestHandlerInterface
{
    use ValidatesWorkFolderLinkTarget;

    /** @SuppressWarnings(PHPMD.ExcessiveParameterList) each kind of object a task may hold has its own repository */
    public function __construct(
        private Validator $validator,
        private WorkFolderTaskRepositoryInterface $tasks,
        private WorkFolderLinkRepositoryInterface $links,
        private LibraryItemRepositoryInterface $libraryItems,
        private DataUnitRepositoryInterface $dataUnits,
        private AssistantRepositoryInterface $assistants,
        private ?AccessResourceResolver $accessResolver = null,
        private ?WorkFolderLinkAccessService $linkAccess = null,
        private ?EntityManagerInterface $em = null,
        private ?\AgentWork\Application\MissionSourceEvents $missionEvents = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'type' => 'required|string|in:library_item,conversation,source,assistant,file,'
                . 'preset,canvas,voice,client_presentation',
            'resource_id' => 'required|uuid',
            'title' => 'string',
            'metadata' => 'array',
            'share_mode' => 'string|in:locked,viewer,folder_role',
        ]);

        $task = $this->findTask($request, $this->tasks, Permission::WORK_FOLDER_EDIT);
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $payload = (object) $request->getParsedBody();
        $type = WorkFolderLinkType::from($payload->type);
        $resourceId = new Id($payload->resource_id);

        $target = null;
        $preview = null;
        if ($this->accessResolver !== null && $this->linkAccess !== null) {
            try {
                $target = $this->accessResolver->resolve($type->resourceType(), $resourceId);
                $preview = $this->linkAccess->preview($user, $task->getFolder(), $type->resourceType(), $target);
            } catch (DomainException $exception) {
                throw new ValidationException(
                    'Linked object was not found.',
                    'resource_id',
                    previous: $exception,
                );
            }
        } else {
            $this->assertLinkTargetBelongsToWorkspace(
                $type,
                $resourceId,
                $task->getFolder()->getWorkspace(),
                $user,
                $this->libraryItems,
                $this->dataUnits,
                $this->assistants
            );
        }

        $duplicates = $this->links
            ->filterByFolder($task->getFolder())
            ->filterByTask($task)
            ->filterByResource($type, $resourceId);
        if ($duplicates->count() > 0) {
            throw new ValidationException('This object is already attached to the task.', 'resource_id');
        }

        $link = new WorkFolderLinkEntity($task->getFolder(), $type, $resourceId, $user);
        $link
            ->setTask($task)
            ->setTitle(property_exists($payload, 'title') ? ($payload->title ?: null) : null)
            ->setMetadata($this->linkMetadataFromPayload($payload));

        $mode = null;
        if ($target !== null && $preview !== null) {
            $mode = property_exists($payload, 'share_mode') && $payload->share_mode
                ? LinkShareMode::from(strtolower((string) $payload->share_mode))
                : LinkShareMode::from(strtolower((string) $preview['default_mode']));
        }
        $persist = function () use ($link, $target, $mode, $user): void {
            if ($target !== null && $mode !== null && $this->linkAccess !== null) {
                $this->linkAccess->apply($user, $link, $target, $mode);
            }
            $this->links->add($link)->flush();
        };
        try {
            if ($this->em !== null && $target !== null) {
                $this->em->getConnection()->transactional(static fn () => $persist());
            } else {
                $persist();
            }
        } catch (DomainException $exception) {
            throw new ValidationException(
                'The selected link sharing mode is not allowed.',
                'share_mode',
                previous: $exception,
            );
        }
        // A document joined to a task is a document added to its folder, for the routines (27/10).
        $this->missionEvents?->folderLink($link);

        return new JsonResponse(new WorkFolderLinkResource($link), StatusCode::CREATED);
    }
}
