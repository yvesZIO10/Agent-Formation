<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\AlertRecipients;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;
use Presentation\Response\JsonResponse;
use Presentation\Services\AlertRecipients;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** What the « Who is told » picker offers for a folder: its readers, and the teams the viewer sees. */
#[Route(path: '/', method: RequestMethod::GET)]
final class ListAlertCandidatesRequestHandler extends AlertRecipientsApi implements RequestHandlerInterface
{
    use AuthorizesWorkFolderAccess;

    public function __construct(private AlertRecipients $recipients)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $folder = $this->recipients->folder((string) ($request->getQueryParams()['folder_id'] ?? ''));
        if ($folder === null || !$folder->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException(param: 'folder_id');
        }
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_READ, $request, $folder);

        $candidates = $this->recipients->candidates($folder, $user);

        return new JsonResponse([
            'people' => array_map(static fn (UserEntity $person): array => [
                'id' => (string) $person->getId(),
                'name' => trim($person->getFirstName()->value . ' ' . $person->getLastName()->value),
                'email' => $person->getEmail()->value,
            ], $candidates['people']),
            'teams' => array_map(static fn (WorkFolderEntity $team): array => [
                'id' => (string) $team->getId(),
                'name' => $team->getName(),
            ], $candidates['teams']),
            'positions' => $candidates['positions'],
        ]);
    }
}
