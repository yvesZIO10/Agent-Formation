<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Access\Domain\ValueObjects\AccessPolicyMode;
use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\AccessQueryScope;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Every folder the viewer can read, with its path, in one answer: the
 * "Inside folder" and "Move to" pickers list them all, however many.
 */
#[Route(path: '/work-folders/paths', method: RequestMethod::GET)]
final class ListWorkFolderPathsRequestHandler extends Api implements RequestHandlerInterface
{
    use AuthorizesWorkFolderAccess;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ?AccessQueryScope $accessScope = null,
        private ?WorkspaceAccessControl $workspaces = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_READ, $request, $workspace);

        $folders = $this->folders($workspace);
        $readable = $this->readable($request, $workspace);
        $data = [];
        foreach (array_keys($folders) as $folderId) {
            if ($readable === null || isset($readable[$folderId])) {
                $data[] = $this->entry($folderId, $folders, $readable);
            }
        }
        usort($data, static fn(array $left, array $right): int => strcasecmp($left['path'], $right['path']));

        $user = $request->getAttribute(UserEntity::class);
        // The creation form offers a team to the owner and managers only (trou n°7).
        $canCreateTeam = $user instanceof UserEntity
            && ($this->workspaces?->canManageWorkspace($user, $workspace) ?? false);

        return new JsonResponse(['object' => 'list', 'data' => $data, 'can_create_team' => $canCreateTeam]);
    }

    /** @return array<string,array{parent:?string,name:string,type:string}> */
    private function folders(WorkspaceEntity $workspace): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT id, parent_id, name, type FROM work_folder'
            . ' WHERE workspace_id = :workspace AND deleted_at IS NULL',
            ['workspace' => $workspace->getId()->getValue()->getBytes()],
            // Typed as binary: SQLite never matches a binary id sent as text.
            ['workspace' => \Doctrine\DBAL\ParameterType::BINARY],
        );
        $folders = [];
        foreach ($rows as $row) {
            $folders[self::uuid((string) $row['id'])] = [
                'parent' => $row['parent_id'] === null ? null : self::uuid((string) $row['parent_id']),
                'name' => (string) $row['name'],
                'type' => (string) $row['type'],
            ];
        }

        return $folders;
    }

    /**
     * The folders the viewer may read, or null when access is not enforced.
     *
     * @return ?array<string,int>
     * @SuppressWarnings(PHPMD.StaticAccess) the access mode is read the way every folder list reads it
     */
    private function readable(ServerRequestInterface $request, WorkspaceEntity $workspace): ?array
    {
        $user = $request->getAttribute(UserEntity::class);
        $enforced = AccessPolicyMode::current() === AccessPolicyMode::ENFORCE;
        if (!$enforced || !$this->accessScope || !$user instanceof UserEntity) {
            return null;
        }

        return array_flip(array_map(
            static fn($readableId): string => (string) $readableId,
            $this->accessScope->ids(ResourceType::WORK_FOLDER, $user, $workspace),
        ));
    }

    /**
     * The readable end of the path, as WorkFolderResource gives it: a folder
     * the viewer cannot read hides itself and what is above it.
     *
     * @param array<string,array{parent:?string,name:string,type:string}> $folders
     * @param ?array<string,int> $readable
     * @return array{id:string,name:string,type:string,path:string,ancestor_ids:list<string>}
     */
    private function entry(string $folderId, array $folders, ?array $readable): array
    {
        $names = [];
        $ancestorIds = [];
        $seen = [$folderId => true];
        $above = $folders[$folderId]['parent'];
        while ($this->climbs($above, $folders, $seen, $readable)) {
            $seen[$above] = true;
            array_unshift($names, $folders[$above]['name']);
            array_unshift($ancestorIds, $above);
            $above = $folders[$above]['parent'];
        }

        return [
            'id' => $folderId,
            'name' => $folders[$folderId]['name'],
            'type' => $folders[$folderId]['type'],
            'path' => implode(' / ', [...$names, $folders[$folderId]['name']]),
            'ancestor_ids' => $ancestorIds,
        ];
    }

    /**
     * @param array<string,array{parent:?string,name:string,type:string}> $folders
     * @param array<string,bool> $seen
     * @param ?array<string,int> $readable
     */
    private function climbs(?string $above, array $folders, array $seen, ?array $readable): bool
    {
        return $above !== null
            && isset($folders[$above])
            && !isset($seen[$above])
            && ($readable === null || isset($readable[$above]));
    }

    private static function uuid(string $bytes): string
    {
        $hex = bin2hex($bytes);

        return implode('-', [
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20),
        ]);
    }
}
