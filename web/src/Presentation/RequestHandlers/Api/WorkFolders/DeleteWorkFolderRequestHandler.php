<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Access\Application\Services\ResourceTrashService;
use Access\Domain\ValueObjects\AccessPolicyMode;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/[uuid:id]', method: RequestMethod::DELETE)]
class DeleteWorkFolderRequestHandler extends WorkFoldersApi implements RequestHandlerInterface
{
    use FindsWorkFolder;

    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderService $service,
        private ?ResourceTrashService $trash = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'id', Permission::WORK_FOLDER_DELETE);

        if (AccessPolicyMode::current() === AccessPolicyMode::ENFORCE) {
            ($this->trash ?? throw new \LogicException('Resource trash service is unavailable.'))
                ->trash($request->getAttribute(\User\Domain\Entities\UserEntity::class), $folder);
        } else {
            try {
                $this->service->assertCanDelete($folder);
            } catch (InvalidArgumentException $th) {
                throw new ValidationException(
                    'This work folder cannot be deleted.',
                    'id',
                    previous: $th,
                );
            }
            $this->folders->remove($folder)->flush();
        }

        return new JsonResponse(['deleted' => true]);
    }
}
