<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Access\Domain\ValueObjects\AccessPolicyMode;
use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\AccessQueryScope;
use InvalidArgumentException;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\CollectionCursorPagination;
use Presentation\Resources\Api\WorkFolderResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use Throwable;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Exceptions\WorkFolderNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;
use User\Domain\Entities\UserEntity;

#[Route(path: '/', method: RequestMethod::GET)]
class ListWorkFoldersRequestHandler extends WorkFoldersApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        EntityManagerInterface $em,
        private ?AccessQueryScope $accessScope = null,
    ) {
        $this->connection = $em->getConnection();
    }

    private Connection $connection;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_READ, $request, $workspace);

        $params = (object) $request->getQueryParams();
        $view = property_exists($params, 'view') ? (string) $params->view : '';
        $trashView = $view === 'trash';
        $folders = $this->folders->filterByWorkspace($workspace);
        $folders = $trashView ? $folders->filterTrashed() : $folders->filterNotTrashed();
        $accessIds = null;
        $user = $request->getAttribute(UserEntity::class);
        if (
            (AccessPolicyMode::current() === AccessPolicyMode::ENFORCE || $trashView)
            && $this->accessScope !== null
            && $user instanceof UserEntity
        ) {
            $accessIds = $this->accessScope->ids(ResourceType::WORK_FOLDER, $user, $workspace, $trashView);
            $folders = $folders->filterById($accessIds);
        }

        if (property_exists($params, 'view') && $params->view) {
            $folders = $this->filterByView(
                $folders,
                (string) $params->view,
                $user instanceof UserEntity ? $user : null,
            );
        }

        if (property_exists($params, 'type') && $params->type) {
            $folders = $folders->filterByType(WorkFolderType::from($params->type));
        }

        if (property_exists($params, 'status') && $params->status) {
            $folders = $folders->filterByStatus(WorkFolderStatus::from($params->status));
        }

        if (property_exists($params, 'parent_id') && $params->parent_id) {
            try {
                $parent = $this->folders->ofId(new Id($params->parent_id));
            } catch (WorkFolderNotFoundException) {
                $parent = null;
            }

            if (!$parent || !$parent->getWorkspace()->getId()->equals($workspace->getId())) {
                return new JsonResponse(new ListResource());
            }

            $folders = $folders->filterByParent($parent);
        }

        if (property_exists($params, 'root') && $params->root) {
            $folders = $folders->filterRoot();
        }

        if (property_exists($params, 'query') && $params->query) {
            $folders = $folders->search($params->query);
        }

        $sort = property_exists($params, 'sort') ? (string) $params->sort : 'recent:desc';
        $folders = $this->sortFolders($folders, $sort);
        $pagination = CollectionCursorPagination::fromParams($request->getQueryParams());
        $legacyCursor = (
            property_exists($params, 'starting_after')
            && $params->starting_after
        ) || (
            property_exists($params, 'ending_before')
            && $params->ending_before
        );
        $folders = $folders->setMaxResults(new MaxResults(
            $legacyCursor ? $pagination->limit + 1 : $pagination->fetchLimit(),
        ));

        $iterator = $folders;
        if (property_exists($params, 'starting_after') && $params->starting_after) {
            $cursor = $this->cursor($params->starting_after, $workspace, 'starting_after', $accessIds);
            $iterator = $folders->startingAfter($cursor);
        } elseif (property_exists($params, 'ending_before') && $params->ending_before) {
            $cursor = $this->cursor($params->ending_before, $workspace, 'ending_before', $accessIds);
            $iterator = $folders->endingBefore($cursor);
        }

        if ($legacyCursor) {
            $page = iterator_to_array($iterator, false);
            $hasMore = count($page) > $pagination->limit;
            if ($hasMore) {
                array_pop($page);
            }
            $meta = [
                'has_more' => $hasMore,
                'next_cursor' => $hasMore && $page !== []
                    ? (string) $page[array_key_last($page)]->getId()
                    : null,
            ];
        } else {
            $paginated = $pagination->page($iterator);
            $page = $paginated['items'];
            $meta = $paginated['meta'];
        }

        $stats = $this->includeStats($params)
            ? $this->statsFor($page)
            : [];

        $res = new ListResource(meta: $meta);

        foreach ($page as $folder) {
            $res->pushData(new WorkFolderResource(
                $folder,
                $stats[(string) $folder->getId()] ?? null
            ));
        }

        return new JsonResponse($res);
    }

    private function filterByView(
        WorkFolderRepositoryInterface $folders,
        string $view,
        ?UserEntity $user,
    ): WorkFolderRepositoryInterface {
        return match ($view) {
            'actionable' => $folders->filterActionable(),
            'clients', 'systems' => $folders->filterByType(WorkFolderType::CLIENT),
            'projects' => $folders->filterByType(WorkFolderType::PROJECT),
            'unfiled' => $folders->filterUnfiled(),
            'shared_with_me' => $user ? $folders->excludeOwnedBy($user) : $folders->filterById([]),
            'trash' => $folders,
            default => $folders,
        };
    }

    private function sortFolders(WorkFolderRepositoryInterface $folders, string $sort): WorkFolderRepositoryInterface
    {
        [$sortBy, $dir] = array_pad(explode(':', $sort, 2), 2, 'desc');
        $direction = strtolower($dir) === 'asc' ? SortDirection::ASC : SortDirection::DESC;

        return match ($sortBy) {
            'name' => $folders->sortByName($direction),
            'recent', 'updated_at' => $folders->sortByUpdated($direction),
            default => $folders->sortByCreated($direction),
        };
    }

    /** @param null|list<Id> $accessIds */
    private function cursor(
        mixed $id,
        WorkspaceEntity $workspace,
        string $param,
        ?array $accessIds = null,
    ): WorkFolderEntity {
        try {
            $folder = $this->folders->ofId(new Id((string) $id));
        } catch (WorkFolderNotFoundException $th) {
            throw new ValidationException('Invalid cursor', $param, previous: $th);
        }

        if (!$folder->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new ValidationException('Invalid cursor', $param);
        }
        if ($accessIds !== null) {
            foreach ($accessIds as $allowed) {
                if ($folder->getId()->equals($allowed)) {
                    return $folder;
                }
            }
            throw new ValidationException('Invalid cursor', $param);
        }

        return $folder;
    }

    private function includeStats(object $params): bool
    {
        if (!property_exists($params, 'include_stats')) {
            return false;
        }

        return in_array(strtolower((string) $params->include_stats), ['1', 'true', 'yes'], true);
    }

    /**
     * @param array<WorkFolderEntity> $folders
     * @return array<string,array<string,mixed>>
     */
    private function statsFor(array $folders): array
    {
        if ($folders === []) {
            return [];
        }

        $stats = [];
        $ids = [];

        foreach ($folders as $folder) {
            $id = (string) $folder->getId();
            $ids[] = $folder->getId()->getValue()->getBytes();
            $stats[$id] = [
                'children_count' => 0,
                'open_tasks_count' => 0,
                'memory_count' => 0,
                'links_count' => 0,
                'contacts_count' => 0,
                'last_activity_at' => $folder->getUpdatedAt() ?: $folder->getCreatedAt(),
            ];
        }

        $this->mergeCount($stats, $this->childrenCounts($ids), 'children_count');
        $this->mergeCount($stats, $this->openTaskCounts($ids), 'open_tasks_count');
        $this->mergeCount($stats, $this->memoryCounts($ids), 'memory_count');
        $this->mergeCount($stats, $this->linkCounts($ids), 'links_count');
        $this->mergeCount($stats, $this->contactCounts($ids), 'contacts_count');
        $this->mergeLastActivity($stats, $this->childFolderActivity($ids));

        foreach (self::ACTIVITY_TABLES as $table) {
            $this->mergeLastActivity($stats, $this->activityOf($table, $ids));
        }

        return $stats;
    }

    /**
     * Tables carrying a folder_id whose most recent change counts as folder
     * activity. The list is closed: no table name ever comes from a request.
     */
    private const ACTIVITY_TABLES = [
        'work_folder_task',
        'work_folder_item',
        'work_folder_link',
        'work_folder_contact',
    ];

    /**
     * Literal statement for one allow-listed activity table (US-028).
     *
     * @throws InvalidArgumentException for any table outside the allow list
     */
    public static function lastActivitySql(string $table): string
    {
        return match ($table) {
            'work_folder_task' => 'SELECT folder_id, MAX(COALESCE(updated_at, created_at)) AS last_activity_at'
                . ' FROM work_folder_task WHERE folder_id IN (:ids) GROUP BY folder_id',
            'work_folder_item' => 'SELECT folder_id, MAX(COALESCE(updated_at, created_at)) AS last_activity_at'
                . ' FROM work_folder_item WHERE folder_id IN (:ids) GROUP BY folder_id',
            'work_folder_link' => 'SELECT folder_id, MAX(COALESCE(updated_at, created_at)) AS last_activity_at'
                . ' FROM work_folder_link WHERE folder_id IN (:ids) GROUP BY folder_id',
            'work_folder_contact' => 'SELECT folder_id, MAX(COALESCE(updated_at, created_at)) AS last_activity_at'
                . ' FROM work_folder_contact WHERE folder_id IN (:ids) GROUP BY folder_id',
            default => throw new InvalidArgumentException('Unknown work folder activity table.'),
        };
    }

    /**
     * @param array<string,array<string,mixed>> $stats
     * @param array<int,array<string,mixed>> $rows
     */
    private function mergeCount(array &$stats, array $rows, string $key): void
    {
        foreach ($rows as $row) {
            $id = $this->idFromBytes($row['folder_id'] ?? null);
            if ($id && isset($stats[$id])) {
                $stats[$id][$key] = (int) $row['total'];
            }
        }
    }

    /**
     * @param array<string,array<string,mixed>> $stats
     * @param array<int,array<string,mixed>> $rows
     */
    private function mergeLastActivity(array &$stats, array $rows): void
    {
        foreach ($rows as $row) {
            $id = $this->idFromBytes($row['folder_id'] ?? null);
            $activity = $this->dateFrom($row['last_activity_at'] ?? null);

            if (!$id || !$activity || !isset($stats[$id])) {
                continue;
            }

            $current = $stats[$id]['last_activity_at'] ?? null;
            if (!$current instanceof DateTimeInterface || $activity > $current) {
                $stats[$id]['last_activity_at'] = $activity;
            }
        }
    }

    // Each statement below is a literal passed straight to executeQuery, so
    // the SQL review (US-028, C2-16) reads the query at the call that runs
    // it; :ids is always a bound binary array parameter.

    /** @param array<string> $ids @return array<int,array<string,mixed>> */
    private function childrenCounts(array $ids): array
    {
        return $this->connection->executeQuery(
            'SELECT parent_id AS folder_id, COUNT(*) AS total FROM work_folder'
            . ' WHERE parent_id IN (:ids) AND deleted_at IS NULL GROUP BY parent_id',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::BINARY],
        )->fetchAllAssociative();
    }

    /** @param array<string> $ids @return array<int,array<string,mixed>> */
    private function openTaskCounts(array $ids): array
    {
        return $this->connection->executeQuery(
            'SELECT folder_id, COUNT(*) AS total FROM work_folder_task'
            . " WHERE folder_id IN (:ids) AND status NOT IN ('done', 'cancelled') GROUP BY folder_id",
            ['ids' => $ids],
            ['ids' => ArrayParameterType::BINARY],
        )->fetchAllAssociative();
    }

    /** @param array<string> $ids @return array<int,array<string,mixed>> */
    private function memoryCounts(array $ids): array
    {
        return $this->connection->executeQuery(
            'SELECT folder_id, COUNT(*) AS total FROM work_folder_item'
            . " WHERE folder_id IN (:ids) AND type IN ('note', 'artifact') GROUP BY folder_id",
            ['ids' => $ids],
            ['ids' => ArrayParameterType::BINARY],
        )->fetchAllAssociative();
    }

    /** @param array<string> $ids @return array<int,array<string,mixed>> */
    private function linkCounts(array $ids): array
    {
        return $this->connection->executeQuery(
            'SELECT folder_id, COUNT(*) AS total FROM work_folder_link'
            . ' WHERE folder_id IN (:ids) AND task_id IS NULL GROUP BY folder_id',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::BINARY],
        )->fetchAllAssociative();
    }

    /** @param array<string> $ids @return array<int,array<string,mixed>> */
    private function contactCounts(array $ids): array
    {
        return $this->connection->executeQuery(
            'SELECT folder_id, COUNT(*) AS total FROM work_folder_contact'
            . ' WHERE folder_id IN (:ids) GROUP BY folder_id',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::BINARY],
        )->fetchAllAssociative();
    }

    /** @param array<string> $ids @return array<int,array<string,mixed>> */
    private function childFolderActivity(array $ids): array
    {
        return $this->connection->executeQuery(
            'SELECT parent_id AS folder_id, MAX(COALESCE(updated_at, created_at)) AS last_activity_at'
            . ' FROM work_folder WHERE parent_id IN (:ids) AND deleted_at IS NULL GROUP BY parent_id',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::BINARY],
        )->fetchAllAssociative();
    }

    /** @param array<string> $ids @return array<int,array<string,mixed>> */
    private function activityOf(string $table, array $ids): array
    {
        // The statement is one of the literals of lastActivitySql(), chosen
        // by a match on the table name; :ids is a bound binary array.
        // nosemgrep: php.doctrine.security.audit.doctrine-dbal-dangerous-query.doctrine-dbal-dangerous-query
        return $this->connection->executeQuery(
            self::lastActivitySql($table),
            ['ids' => $ids],
            ['ids' => ArrayParameterType::BINARY],
        )->fetchAllAssociative();
    }

    private function idFromBytes(mixed $bytes): ?string
    {
        if (!is_string($bytes) || $bytes === '') {
            return null;
        }

        try {
            return Uuid::fromBytes($bytes)->toString();
        } catch (Throwable) {
            return null;
        }
    }

    private function dateFrom(mixed $value): ?DateTimeImmutable
    {
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }

        if (!$value) {
            return null;
        }

        try {
            return new DateTimeImmutable((string) $value);
        } catch (Throwable) {
            return null;
        }
    }
}
