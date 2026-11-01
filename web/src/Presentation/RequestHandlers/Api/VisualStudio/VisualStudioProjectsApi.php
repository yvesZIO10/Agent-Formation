<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\VisualStudio;

use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessPolicyMode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Path;
use Presentation\Middlewares\VisualStudioFeatureMiddleware;
use Ramsey\Uuid\Exception\InvalidUuidStringException;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Exceptions\HttpException;
use Easy\Http\Message\StatusCode;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Validation\ValidationException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use VisualStudio\Domain\Exceptions\VisualStudioProjectNotFoundException;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Exceptions\WorkFolderNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use User\Domain\ValueObjects\Role as PlatformRole;

#[Middleware(VisualStudioFeatureMiddleware::class)]
#[Path('/visual-studio/projects')]
abstract class VisualStudioProjectsApi extends Api
{
    /** Un identifiant mal formé est une erreur de requête (422), pas un 500. */
    protected function idOrFail(string $value, string $param): Id
    {
        try {
            return new Id($value);
        } catch (InvalidUuidStringException $th) {
            throw new ValidationException('Identifiant invalide.', $param, previous: $th);
        }
    }

    protected function findProject(
        VisualStudioProjectRepositoryInterface $projects,
        string $id,
        WorkspaceEntity $workspace,
        UserEntity $user,
        AccessCapability $capability = AccessCapability::READ,
    ): VisualStudioProjectEntity {
        try {
            $project = $projects->ofId($this->idOrFail($id, 'id'));
        } catch (VisualStudioProjectNotFoundException $th) {
            throw new NotFoundException(previous: $th);
        }

        if (AccessPolicyMode::current() === AccessPolicyMode::ENFORCE) {
            if (
                $user->getRole() !== PlatformRole::ADMIN
                && !$project->getWorkspace()->getId()->equals($workspace->getId())
            ) {
                throw new NotFoundException();
            }
            /** @var AccessDecisionService|null $access */
            $access = \Application::make(AccessDecisionService::class);
            if ($access === null) {
                throw new NotFoundException();
            }
            $decision = $access->decide($user, $project, requestedCapability: $capability);
            if (!$decision->grants($capability)) {
                if (!$decision->grants(AccessCapability::READ)) {
                    throw new NotFoundException();
                }
                throw new HttpException(statusCode: StatusCode::FORBIDDEN);
            }
        } elseif (
            $user->getRole() !== PlatformRole::ADMIN
            && (!$project->getWorkspace()->getId()->equals($workspace->getId())
                || !$project->getUser()->getId()->equals($user->getId()))
        ) {
            throw new NotFoundException();
        }

        return $project;
    }

    protected function normalizeArray(mixed $value): array
    {
        if (!is_array($value) && !is_object($value)) {
            return [];
        }

        return json_decode(json_encode($value), true) ?: [];
    }

    /**
     * Clés que seul le serveur écrit : le partage public (droit PUBLISH,
     * jeton aléatoire), le type de document et l'état de modèle. Le client
     * renvoie les métadonnées entières à chaque sauvegarde ; sans ce garde,
     * un onglet périmé ré-activerait un partage révoqué, et n'importe quel
     * éditeur pourrait publier avec un jeton de son choix.
     */
    private const SERVER_METADATA_KEYS = ['read_only_share', 'document_type', 'source'];

    /** @return array<string,mixed> */
    protected function keepServerMetadata(array $incoming, ?array $current): array
    {
        foreach ($incoming as $key => $value) {
            if (in_array($key, self::SERVER_METADATA_KEYS, true) || str_starts_with((string) $key, 'template_')) {
                unset($incoming[$key]);
            }
        }

        foreach ($current ?? [] as $key => $value) {
            if (in_array($key, self::SERVER_METADATA_KEYS, true) || str_starts_with((string) $key, 'template_')) {
                $incoming[$key] = $value;
            }
        }

        return $incoming;
    }

    protected function normalizeProjectMetadata(
        mixed $value,
        WorkFolderRepositoryInterface $folders,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?array $current = null,
    ): ?array {
        if (!$value) {
            return $current ? $this->keepServerMetadata([], $current) ?: null : null;
        }

        $metadata = $this->keepServerMetadata($this->normalizeArray($value), $current);
        $folderId = trim((string) ($metadata['work_folder_id'] ?? ''));

        if ($folderId === '') {
            return $this->clearWorkFolderMetadata($metadata);
        }

        try {
            $folder = $folders->ofId($this->idOrFail($folderId, 'metadata.work_folder_id'));
        } catch (WorkFolderNotFoundException $th) {
            throw new ValidationException(
                'Selected work folder is not available.',
                'metadata.work_folder_id',
                previous: $th
            );
        }

        if (!$folder->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new ValidationException(
                'Selected work folder is not available.',
                'metadata.work_folder_id'
            );
        }

        if (AccessPolicyMode::current() === AccessPolicyMode::ENFORCE) {
            /** @var AccessDecisionService|null $access */
            $access = \Application::make(AccessDecisionService::class);
            if ($access === null || !$access->isGranted(AccessCapability::CREATE_CHILD, $user, $folder)) {
                throw new ValidationException(
                    'Selected work folder is not available.',
                    'metadata.work_folder_id',
                );
            }
        } else {
            (new WorkFolderAccessControl())->denyUnlessGranted(
                Permission::WORK_FOLDER_READ,
                $user,
                $workspace
            );
        }

        return $this->mergeWorkFolderMetadata($metadata, $folder);
    }

    protected function folderFromMetadata(
        ?array $metadata,
        WorkFolderRepositoryInterface $folders,
    ): ?WorkFolderEntity {
        $id = trim((string) ($metadata['work_folder_id'] ?? ''));
        if ($id === '') {
            return null;
        }
        try {
            return $folders->ofId($this->idOrFail($id, 'metadata.work_folder_id'));
        } catch (WorkFolderNotFoundException $exception) {
            throw new ValidationException(
                'Selected work folder is not available.',
                'metadata.work_folder_id',
                previous: $exception,
            );
        }
    }

    private function mergeWorkFolderMetadata(array $metadata, WorkFolderEntity $folder): array
    {
        $parent = $folder->getParent();
        $metadata = $this->clearWorkFolderMetadata($metadata);

        return [
            ...$metadata,
            'work_folder_href' => '/app/work-folders/' . (string) $folder->getId(),
            'work_folder_id' => (string) $folder->getId(),
            'work_folder_name' => $folder->getName(),
            'work_folder_parent_id' => $parent ? (string) $parent->getId() : '',
            'work_folder_parent_name' => $parent ? $parent->getName() : '',
            'work_folder_summary' => $folder->getSummary() ?: '',
            'work_folder_type' => $folder->getType()->value,
        ];
    }

    private function clearWorkFolderMetadata(array $metadata): array
    {
        foreach (
            [
            'work_folder_href',
            'work_folder_id',
            'work_folder_name',
            'work_folder_parent_id',
            'work_folder_parent_name',
            'work_folder_summary',
            'work_folder_type',
            ] as $key
        ) {
            unset($metadata[$key]);
        }

        return $metadata;
    }
}
