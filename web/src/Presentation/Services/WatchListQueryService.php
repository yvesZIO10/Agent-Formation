<?php

declare(strict_types=1);

namespace Presentation\Services;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Watch\Domain\Entities\WatchAlertEntity;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\ValueObjects\WatchHealth;
use Watch\Domain\ValueObjects\WatchStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderStatus;
use Workspace\Domain\Entities\WorkspaceEntity;

final class WatchListQueryService
{
    private const RECENT_ALERT_WINDOW_HOURS = 24;
    private const OVERDUE_GRACE_MINUTES = 5;
    private const LIKE_ESCAPE = '!';

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param null|list<string> $folderIds
     * @param array{page:int,limit:int,offset:int} $pagination
     * @return array{
     *     watches:iterable<mixed>,
     *     total:int,
     *     summary:array<string,int>,
     *     generated_at:DateTimeImmutable
     * }
     */
    public function fetch(
        WorkspaceEntity $workspace,
        ?array $folderIds,
        WatchListFilters $filters,
        array $pagination,
    ): array {
        $now = new DateTimeImmutable();
        $overdueBefore = $now->modify(
            '-' . self::OVERDUE_GRACE_MINUTES . ' minutes',
        );

        $listQuery = $this->baseQuery(
            $workspace,
            $folderIds,
            $filters->state,
        )
            ->select('watch', 'folder')
            ->addSelect($this->severityExpression() . ' AS HIDDEN severity')
            ->addSelect(
                'CASE WHEN watch.nextRunAt IS NULL'
                . ' THEN 1 ELSE 0 END AS HIDDEN nextRunMissing',
            )
            ->setParameter(
                'overdueBefore',
                $overdueBefore,
                Types::DATETIME_IMMUTABLE,
            );
        $this->applyState($listQuery, $filters->state, $overdueBefore);
        $this->applySearch($listQuery, $filters->query);
        $listQuery
            ->orderBy('severity', 'ASC')
            ->addOrderBy('nextRunMissing', 'ASC')
            ->addOrderBy('watch.nextRunAt', 'ASC')
            ->addOrderBy('watch.name', 'ASC')
            ->addOrderBy('watch.identifier.value', 'ASC')
            ->setFirstResult($pagination['offset'])
            ->setMaxResults($pagination['limit']);

        $totalQuery = $this->baseQuery(
            $workspace,
            $folderIds,
            $filters->state,
        )->select('COUNT(watch.identifier.value)');
        $this->applyState($totalQuery, $filters->state, $overdueBefore);
        $this->applySearch($totalQuery, $filters->query);

        return [
            'watches' => $listQuery->getQuery()->getResult(),
            'total' => (int) $totalQuery
                ->getQuery()
                ->getSingleScalarResult(),
            'summary' => $this->summary(
                $workspace,
                $folderIds,
                $now,
                $overdueBefore,
            ),
            'generated_at' => $now,
        ];
    }

    /** @param null|list<string> $folderIds */
    private function baseQuery(
        WorkspaceEntity $workspace,
        ?array $folderIds,
        string $state = 'all',
    ): QueryBuilder {
        $query = $this->entityManager->createQueryBuilder()
            ->from(WatchEntity::class, 'watch')
            ->innerJoin('watch.folder', 'folder')
            ->andWhere('watch.workspace = :workspace')
            ->andWhere('folder.status = :folderStatus')
            ->andWhere('folder.deletedAt IS NULL')
            ->setParameter(
                'workspace',
                $workspace->getId()->getValue()->getBytes(),
                Types::BINARY,
            )
            ->setParameter(
                'folderStatus',
                WorkFolderStatus::ACTIVE->value,
                Types::STRING,
            );

        if ($state !== 'archived') {
            $query
                ->andWhere('watch.status != :archived')
                ->setParameter(
                    'archived',
                    WatchStatus::ARCHIVED->value,
                    Types::STRING,
                );
        }

        if ($folderIds === null) {
            return $query;
        }

        if ($folderIds === []) {
            return $query->andWhere('1 = 0');
        }

        return $query
            ->andWhere('folder.id.value IN (:folderIds)')
            ->setParameter(
                'folderIds',
                $folderIds,
                ArrayParameterType::BINARY,
            );
    }

    private function applyState(
        QueryBuilder $query,
        string $state,
        DateTimeImmutable $overdueBefore,
    ): void {
        match ($state) {
            'archived' => $this->applyStatus(
                $query,
                'archivedOnly',
                WatchStatus::ARCHIVED,
            ),
            'active' => $this->applyStatus(
                $query,
                'active',
                WatchStatus::ACTIVE,
            ),
            'paused' => $this->applyStatus(
                $query,
                'paused',
                WatchStatus::PAUSED,
            ),
            'error' => $this->applyHealth($query, WatchHealth::ERROR),
            'degraded' => $this->applyHealth(
                $query,
                WatchHealth::DEGRADED,
            ),
            'overdue' => $this->applyOverdue($query, $overdueBefore),
            'attention' => $this->applyAttention($query, $overdueBefore),
            default => $query,
        };
    }

    private function applyStatus(
        QueryBuilder $query,
        string $parameter,
        WatchStatus $status,
    ): QueryBuilder {
        return $query
            ->andWhere('watch.status = :' . $parameter)
            ->setParameter($parameter, $status->value, Types::STRING);
    }

    private function applyHealth(
        QueryBuilder $query,
        WatchHealth $health,
    ): QueryBuilder {
        return $query
            ->andWhere('watch.status = :active')
            ->andWhere('watch.health = :health')
            ->setParameter(
                'active',
                WatchStatus::ACTIVE->value,
                Types::STRING,
            )
            ->setParameter('health', $health->value, Types::STRING);
    }

    private function applyOverdue(
        QueryBuilder $query,
        DateTimeImmutable $overdueBefore,
    ): QueryBuilder {
        return $query
            ->andWhere('watch.status = :active')
            ->andWhere($this->overdueExpression())
            ->setParameter(
                'active',
                WatchStatus::ACTIVE->value,
                Types::STRING,
            )
            ->setParameter(
                'overdueBefore',
                $overdueBefore,
                Types::DATETIME_IMMUTABLE,
            );
    }

    private function applyAttention(
        QueryBuilder $query,
        DateTimeImmutable $overdueBefore,
    ): QueryBuilder {
        return $query
            ->andWhere('watch.status = :active')
            ->andWhere(
                '(watch.health IN (:attentionHealth) OR '
                . $this->overdueExpression() . ')',
            )
            ->setParameter(
                'active',
                WatchStatus::ACTIVE->value,
                Types::STRING,
            )
            ->setParameter(
                'attentionHealth',
                [WatchHealth::ERROR->value, WatchHealth::DEGRADED->value],
            )
            ->setParameter(
                'overdueBefore',
                $overdueBefore,
                Types::DATETIME_IMMUTABLE,
            );
    }

    private function applySearch(QueryBuilder $query, string $search): void
    {
        if ($search === '') {
            return;
        }

        $needle = str_replace(
            [self::LIKE_ESCAPE, '%', '_'],
            [
                self::LIKE_ESCAPE . self::LIKE_ESCAPE,
                self::LIKE_ESCAPE . '%',
                self::LIKE_ESCAPE . '_',
            ],
            mb_strtolower($search),
        );
        $escape = ' ESCAPE \'' . self::LIKE_ESCAPE . '\'';

        $query
            ->andWhere(
                '(LOWER(watch.name) LIKE :search' . $escape
                . ' OR LOWER(COALESCE(watch.topic, \'\')) LIKE :search'
                . $escape
                . ' OR LOWER(folder.name) LIKE :search' . $escape . ')',
            )
            ->setParameter('search', '%' . $needle . '%');
    }

    /**
     * @param null|list<string> $folderIds
     * @return array<string,int>
     */
    private function summary(
        WorkspaceEntity $workspace,
        ?array $folderIds,
        DateTimeImmutable $now,
        DateTimeImmutable $overdueBefore,
    ): array {
        $query = $this->baseQuery($workspace, $folderIds)
            ->select('COUNT(watch.identifier.value) AS total')
            ->addSelect(
                'SUM(CASE WHEN watch.status = :active'
                . ' THEN 1 ELSE 0 END) AS active',
            )
            ->addSelect(
                'SUM(CASE WHEN watch.status = :active'
                . ' AND (watch.health IN (:attentionHealth) OR '
                . $this->overdueExpression() . ')'
                . ' THEN 1 ELSE 0 END) AS attention',
            )
            ->addSelect(
                'SUM(CASE WHEN watch.status = :active AND '
                . $this->overdueExpression()
                . ' THEN 1 ELSE 0 END) AS overdue',
            )
            ->addSelect(
                'COUNT(DISTINCT folder.id.value) AS coveredFolders',
            )
            ->setParameter(
                'active',
                WatchStatus::ACTIVE->value,
                Types::STRING,
            )
            ->setParameter(
                'attentionHealth',
                [WatchHealth::ERROR->value, WatchHealth::DEGRADED->value],
            )
            ->setParameter(
                'overdueBefore',
                $overdueBefore,
                Types::DATETIME_IMMUTABLE,
            );
        $row = (array) $query->getQuery()->getSingleResult();
        $archived = $this->archivedCount($workspace, $folderIds);

        return [
            'active' => (int) ($row['active'] ?? 0),
            'attention' => (int) ($row['attention'] ?? 0),
            'overdue' => (int) ($row['overdue'] ?? 0),
            'archived' => $archived,
            'recent_alerts' => $this->recentAlerts(
                $workspace,
                $folderIds,
                $now->modify(
                    '-' . self::RECENT_ALERT_WINDOW_HOURS . ' hours',
                ),
            ),
            'recent_alert_window_hours' => self::RECENT_ALERT_WINDOW_HOURS,
            'covered_folders' => (int) ($row['coveredFolders'] ?? 0),
        ];
    }

    /** @param null|list<string> $folderIds */
    private function archivedCount(
        WorkspaceEntity $workspace,
        ?array $folderIds,
    ): int {
        return (int) $this->baseQuery($workspace, $folderIds, 'archived')
            ->select('COUNT(watch.identifier.value)')
            ->andWhere('watch.status = :archivedOnly')
            ->setParameter(
                'archivedOnly',
                WatchStatus::ARCHIVED->value,
                Types::STRING,
            )
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** @param null|list<string> $folderIds */
    private function recentAlerts(
        WorkspaceEntity $workspace,
        ?array $folderIds,
        DateTimeImmutable $since,
    ): int {
        if ($folderIds === []) {
            return 0;
        }

        $query = $this->entityManager->createQueryBuilder()
            ->select('COUNT(alert.identifier.value)')
            ->from(WatchAlertEntity::class, 'alert')
            ->innerJoin('alert.watch', 'watch')
            ->innerJoin('watch.folder', 'folder')
            ->andWhere('watch.workspace = :workspace')
            ->andWhere('watch.status != :archived')
            ->andWhere('folder.status = :folderStatus')
            ->andWhere('folder.deletedAt IS NULL')
            ->andWhere('alert.createdAt >= :since')
            ->setParameter(
                'workspace',
                $workspace->getId()->getValue()->getBytes(),
                Types::BINARY,
            )
            ->setParameter(
                'archived',
                WatchStatus::ARCHIVED->value,
                Types::STRING,
            )
            ->setParameter(
                'folderStatus',
                WorkFolderStatus::ACTIVE->value,
                Types::STRING,
            )
            ->setParameter(
                'since',
                $since,
                Types::DATETIME_IMMUTABLE,
            );

        if ($folderIds !== null) {
            $query
                ->andWhere('folder.id.value IN (:folderIds)')
                ->setParameter(
                    'folderIds',
                    $folderIds,
                    ArrayParameterType::BINARY,
                );
        }

        return (int) $query->getQuery()->getSingleScalarResult();
    }

    private function overdueExpression(): string
    {
        return '(watch.nextRunAt IS NULL OR watch.nextRunAt < :overdueBefore)';
    }

    private function severityExpression(): string
    {
        return 'CASE'
            . ' WHEN watch.status = \'' . WatchStatus::ACTIVE->value . '\''
            . ' AND watch.health = \'' . WatchHealth::ERROR->value . '\' THEN 0'
            . ' WHEN watch.status = \'' . WatchStatus::ACTIVE->value . '\''
            . ' AND watch.health = \'' . WatchHealth::DEGRADED->value . '\' THEN 1'
            . ' WHEN watch.status = \'' . WatchStatus::ACTIVE->value . '\''
            . ' AND ' . $this->overdueExpression() . ' THEN 2'
            . ' ELSE 3 END';
    }
}
