<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\AgentRunEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\Entities\WorkstationEntity;
use Agent\Domain\ValueObjects\AgentRunStatus;
use Agent\Domain\ValueObjects\TrainingRequestStatus;
use Agent\Domain\ValueObjects\WorkstationStatus;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Shared\Infrastructure\Alerts\Alerts;
use Shared\Infrastructure\Notifications\Notifications;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Real-time workstation fleet supervision (Lot 9, PR 1):
 * live status, agent version drift, per-workstation queue depth & 7-day reliability,
 * super-admin global fleet overview, and automated offline / repeated-failure alerts.
 */
final class WorkstationSupervision
{
    public const OFFLINE_ALERT_MINUTES = 15;
    public const CONSECUTIVE_FAILURES_ALERT = 3;

    public function __construct(
        private EntityManagerInterface $em,
        private WorkspaceScope $scope,
        private Alerts $alerts,
        private Notifications $notifications,
        #[Inject('option.agent.target_version')]
        private ?string $optionTargetVersion = null,
        #[Inject('option.agent.offline_alert_minutes')]
        private ?int $optionOfflineAlertMinutes = null,
        #[Inject('option.agent.consecutive_failures_alert')]
        private ?int $optionFailureAlert = null,
    ) {
    }

    /** Target minimum agent version from admin option (`agent.target_version`) or env (`AGENT_TARGET_VERSION`). */
    public function targetAgentVersion(): ?string
    {
        $opt = trim((string) $this->optionTargetVersion);
        if ($opt !== '') {
            return mb_substr($opt, 0, 32);
        }
        $raw = trim((string) ($_ENV['AGENT_TARGET_VERSION'] ?? getenv('AGENT_TARGET_VERSION') ?: ''));

        return $raw === '' ? null : mb_substr($raw, 0, 32);
    }

    public function offlineAlertMinutes(): int
    {
        $n = (int) ($this->optionOfflineAlertMinutes ?? self::OFFLINE_ALERT_MINUTES);

        return max(5, min(1440, $n));
    }

    public function consecutiveFailuresThreshold(): int
    {
        $n = (int) ($this->optionFailureAlert ?? self::CONSECUTIVE_FAILURES_ALERT);

        return max(1, min(20, $n));
    }

    /**
     * Enriched supervision snapshot for one workspace (or one creator's PCs).
     *
     * @return array{summary:array<string,mixed>,items:list<array{workstation:WorkstationEntity,stats:array<string,mixed>}>}
     */
    public function summarizeWorkspace(WorkspaceEntity $workspace, ?UserEntity $onlyOwner = null): array
    {
        /** @var list<WorkstationEntity> $workstations */
        $workstations = $this->em->getRepository(WorkstationEntity::class)->findBy(
            $onlyOwner === null ? [] : ['user' => $onlyOwner],
            ['createdAt' => 'DESC'],
        );

        $target = $this->targetAgentVersion();
        $queuedByUser = $this->queuedRequestsByOwner($workspace);
        $runStats = $this->runStats7d($workstations);

        $summary = [
            'total' => count($workstations),
            'active' => 0,
            'online' => 0,
            'busy' => 0,
            'offline' => 0,
            'outdated' => 0,
            'error' => 0,
            'queued_requests' => 0,
            'runs_7d' => 0,
            'failed_7d' => 0,
            'success_rate_7d' => null,
            'target_agent_version' => $target,
        ];

        $countedOwners = [];
        $items = [];
        foreach ($workstations as $ws) {
            $id = (string) $ws->getId();
            $live = $ws->liveStatus($target);
            if ($ws->isActive()) {
                $summary['active']++;
            }
            if (isset($summary[$live])) {
                $summary[$live]++;
            }
            if ($ws->isActive() && $ws->isOutdated($target) && $live !== 'outdated') {
                $summary['outdated']++;
            }

            $ownerId = $ws->getUser() === null ? null : (string) $ws->getUser()->getId();
            $queued = $ownerId !== null ? ($queuedByUser[$ownerId] ?? 0) : 0;
            if ($ownerId !== null && !isset($countedOwners[$ownerId])) {
                $summary['queued_requests'] += $queued;
                $countedOwners[$ownerId] = true;
            }

            $st = $runStats[$id] ?? ['runs_7d' => 0, 'failed_7d' => 0, 'success_rate_7d' => null, 'recent_runs' => []];
            $summary['runs_7d'] += $st['runs_7d'];
            $summary['failed_7d'] += $st['failed_7d'];

            $items[] = [
                'workstation' => $ws,
                'stats' => [
                    'live_status' => $live,
                    'outdated' => $ws->isOutdated($target),
                    'queued_requests' => $queued,
                    'runs_7d' => $st['runs_7d'],
                    'failed_7d' => $st['failed_7d'],
                    'success_rate_7d' => $st['success_rate_7d'],
                    'recent_runs' => $st['recent_runs'],
                ],
            ];
        }

        if ($summary['runs_7d'] > 0) {
            $summary['success_rate_7d'] = round((($summary['runs_7d'] - $summary['failed_7d']) / $summary['runs_7d']) * 100, 1);
        }

        return ['summary' => $summary, 'items' => $items];
    }

    /**
     * Global fleet overview for the super-admin supervision console (`/admin/api/workstations`).
     *
     * @return array{summary:array<string,mixed>,data:list<array<string,mixed>>}
     */
    public function summarizeFleet(?string $workspaceId = null, ?string $statusFilter = null): array
    {
        return $this->scope->global(function () use ($workspaceId, $statusFilter): array {
            /** @var list<WorkstationEntity> $all */
            $all = $this->em->getRepository(WorkstationEntity::class)->findBy([], ['createdAt' => 'DESC'], 500);
            $target = $this->targetAgentVersion();
            $queuedByUser = $this->queuedRequestsByOwner(null);
            $runStats = $this->runStats7d($all);

            $summary = [
                'total' => 0,
                'active' => 0,
                'online' => 0,
                'busy' => 0,
                'offline' => 0,
                'outdated' => 0,
                'error' => 0,
                'revoked' => 0,
                'queued_requests' => array_sum($queuedByUser),
                'runs_7d' => 0,
                'failed_7d' => 0,
                'success_rate_7d' => null,
                'target_agent_version' => $target,
            ];

            $rows = [];
            foreach ($all as $ws) {
                $company = $ws->getWorkspace();
                if ($workspaceId !== null && $workspaceId !== '' && (string) $company->getId() !== $workspaceId) {
                    continue;
                }
                $live = $ws->liveStatus($target);
                $summary['total']++;
                if ($ws->isActive()) {
                    $summary['active']++;
                }
                if (isset($summary[$live])) {
                    $summary[$live]++;
                }
                if ($ws->isActive() && $ws->isOutdated($target) && $live !== 'outdated') {
                    $summary['outdated']++;
                }
                $id = (string) $ws->getId();
                $st = $runStats[$id] ?? ['runs_7d' => 0, 'failed_7d' => 0, 'success_rate_7d' => null, 'recent_runs' => []];
                $summary['runs_7d'] += $st['runs_7d'];
                $summary['failed_7d'] += $st['failed_7d'];

                if ($statusFilter !== null && $statusFilter !== '' && $statusFilter !== 'all') {
                    if ($statusFilter === 'outdated' ? !$ws->isOutdated($target) : $live !== $statusFilter) {
                        continue;
                    }
                }

                $owner = $ws->getUser();
                $ownerId = $owner === null ? null : (string) $owner->getId();
                $rows[] = [
                    'id' => $id,
                    'name' => $ws->getName()->value,
                    'workspace' => [
                        'id' => (string) $company->getId(),
                        'name' => $company->getName()->value,
                    ],
                    'owner' => $owner === null ? null : [
                        'id' => $ownerId,
                        'name' => trim($owner->getFirstName()->value . ' ' . $owner->getLastName()->value),
                    ],
                    'status' => $ws->getStatus()->value,
                    'live_status' => $live,
                    'agent_version' => $ws->getAgentVersion(),
                    'os_version' => $ws->getOsVersion(),
                    'runtime_state' => $ws->getRuntimeState(),
                    'disk_free_mb' => $ws->getDiskFreeMb(),
                    'last_error' => $ws->getLastError(),
                    'outdated' => $ws->isOutdated($target),
                    'queued_requests' => $ownerId !== null ? ($queuedByUser[$ownerId] ?? 0) : 0,
                    'runs_7d' => $st['runs_7d'],
                    'failed_7d' => $st['failed_7d'],
                    'success_rate_7d' => $st['success_rate_7d'],
                    'recent_runs' => $st['recent_runs'],
                    'last_seen_at' => $ws->getLastSeenAt()?->getTimestamp(),
                    'last_heartbeat_at' => $ws->getLastHeartbeatAt()?->getTimestamp(),
                    'created_at' => $ws->getCreatedAt()->getTimestamp(),
                ];
            }

            if ($summary['runs_7d'] > 0) {
                $summary['success_rate_7d'] = round((($summary['runs_7d'] - $summary['failed_7d']) / $summary['runs_7d']) * 100, 1);
            }

            return ['summary' => $summary, 'data' => $rows];
        });
    }

    /** Compact fleet counts for `/admin/api/status`. */
    /** @return array<string,mixed> */
    public function fleetHealthCounts(): array
    {
        return $this->summarizeFleet()['summary'];
    }

    /**
     * Scheduled check (invoked by `CheckWorkstationHealth`):
     * raises alerts when an active workstation is offline > 15 min with queued requests
     * or hits 3 consecutive failed runs in the last 24h.
     */
    public function checkAlerts(): int
    {
        return $this->scope->global(function (): int {
            /** @var list<WorkstationEntity> $active */
            $active = $this->em->getRepository(WorkstationEntity::class)->findBy(['status' => WorkstationStatus::ACTIVE]);
            if ($active === []) {
                return 0;
            }
            $queuedByUser = $this->queuedRequestsByOwner(null);
            $offlineMinutes = $this->offlineAlertMinutes();
            $failureThreshold = $this->consecutiveFailuresThreshold();
            $offlineCutoff = new DateTimeImmutable("-{$offlineMinutes} minutes");
            $recentCutoff = new DateTimeImmutable('-24 hours');
            $raised = 0;

            foreach ($active as $ws) {
                $company = $ws->getWorkspace();
                $owner = $ws->getUser();
                $ownerId = $owner === null ? null : (string) $owner->getId();
                $queued = $ownerId !== null ? ($queuedByUser[$ownerId] ?? 0) : 0;

                // 1. Offline > threshold while requests wait in queue for this workstation's owner.
                if ($queued > 0 && ($ws->getLastSeenAt() === null || $ws->getLastSeenAt() < $offlineCutoff)) {
                    $msg = sprintf(
                        'Poste hors ligne (%s · %s) : %d demande(s) en attente depuis plus de %d min.',
                        $ws->getName()->value,
                        $company->getName()->value,
                        $queued,
                        $offlineMinutes,
                    );
                    $this->alerts->add($msg);
                    $this->notifyCompanyOwner($company, $ws, 'Poste hors ligne avec demandes en attente', $msg);
                    $raised++;
                }

                // 2. Repeated consecutive failed runs in the last 24 hours.
                $recent = $this->em->createQueryBuilder()
                    ->select('r')
                    ->from(AgentRunEntity::class, 'r')
                    ->where('r.workstation = :ws AND r.startedAt >= :since AND r.status <> :running')
                    ->setParameter('ws', $ws->getId()->getValue()->getBytes())
                    ->setParameter('since', $recentCutoff)
                    ->setParameter('running', AgentRunStatus::RUNNING->value)
                    ->orderBy('r.startedAt', 'DESC')
                    ->setMaxResults($failureThreshold)
                    ->getQuery()
                    ->getResult();

                if (count($recent) === $failureThreshold) {
                    $allFailed = true;
                    foreach ($recent as $run) {
                        if ($run->getStatus() !== AgentRunStatus::FAILED) {
                            $allFailed = false;
                            break;
                        }
                    }
                    if ($allFailed) {
                        $msg = sprintf(
                            'Poste en échec répété (%s · %s) : %d échecs consécutifs sur les dernières 24 h.',
                            $ws->getName()->value,
                            $company->getName()->value,
                            $failureThreshold,
                        );
                        $this->alerts->add($msg);
                        $this->notifyCompanyOwner($company, $ws, 'Échecs répétés sur un poste', $msg);
                        $raised++;
                    }
                }
            }

            return $raised;
        });
    }

    private function notifyCompanyOwner(WorkspaceEntity $company, WorkstationEntity $ws, string $title, string $body): void
    {
        $owner = $company->getOwner();
        if ($owner === null) {
            return;
        }
        $wsId = (string) $company->getId();
        $userId = (string) $owner->getId();
        // Deduplicate bell notifications for the same alert title within 6 hours.
        $recent = (int) $this->em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM notification WHERE workspace_id = UNHEX(?) AND user_id = UNHEX(?) AND kind = 'workstation_alert' AND title = ? AND created_at > ?",
            [str_replace('-', '', $wsId), str_replace('-', '', $userId), $title, time() - 6 * 3600],
        );
        if ($recent > 0) {
            return;
        }
        $this->notifications->notify($userId, $wsId, 'workstation_alert', $title, '/app/workstations', $body);
    }

    /** @return array<string,int> owner UUID => count of requests waiting for a run */
    private function queuedRequestsByOwner(?WorkspaceEntity $workspace): array
    {
        $statuses = array_map(static fn(TrainingRequestStatus $s): string => $s->value, TrainingRequestStatus::waitingForARun());
        $placeholders = implode(',', array_fill(0, count($statuses), '?'));
        $sql = "SELECT LOWER(HEX(requested_by_id)) AS uid, COUNT(*) AS cnt FROM training_request WHERE requested_by_id IS NOT NULL AND status IN ({$placeholders})";
        $params = $statuses;
        if ($workspace !== null) {
            $sql .= ' AND workspace_id = UNHEX(?)';
            $params[] = str_replace('-', '', (string) $workspace->getId());
        }
        $sql .= ' GROUP BY requested_by_id';

        $rows = $this->em->getConnection()->fetchAllAssociative($sql, $params);
        $out = [];
        foreach ($rows as $row) {
            $hex = (string) $row['uid'];
            if (strlen($hex) === 32) {
                $uuid = sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
                $out[$uuid] = (int) $row['cnt'];
            }
        }

        return $out;
    }

    /**
     * Computes 7-day run count, failures, success rate, and last 5 runs per workstation.
     *
     * @param list<WorkstationEntity> $workstations
     * @return array<string,array{runs_7d:int,failed_7d:int,success_rate_7d:?float,recent_runs:list<array<string,mixed>>}>
     */
    private function runStats7d(array $workstations): array
    {
        if ($workstations === []) {
            return [];
        }
        $since = (new DateTimeImmutable('-7 days'))->format('Y-m-d H:i:s');
        $ids = array_map(static fn(WorkstationEntity $w): string => str_replace('-', '', (string) $w->getId()), $workstations);
        $placeholders = implode(',', array_fill(0, count($ids), 'UNHEX(?)'));

        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT LOWER(HEX(id)) AS rid, LOWER(HEX(workstation_id)) AS wid, kind, status, duration_seconds, started_at
             FROM agent_run
             WHERE workstation_id IN ({$placeholders}) AND started_at >= ?
             ORDER BY started_at DESC",
            [...$ids, $since],
        );

        $stats = [];
        foreach ($rows as $row) {
            $wHex = (string) $row['wid'];
            $wid = sprintf('%s-%s-%s-%s-%s', substr($wHex, 0, 8), substr($wHex, 8, 4), substr($wHex, 12, 4), substr($wHex, 16, 4), substr($wHex, 20, 12));
            $rHex = (string) $row['rid'];
            $rid = sprintf('%s-%s-%s-%s-%s', substr($rHex, 0, 8), substr($rHex, 8, 4), substr($rHex, 12, 4), substr($rHex, 16, 4), substr($rHex, 20, 12));

            $stats[$wid] ??= ['runs_7d' => 0, 'failed_7d' => 0, 'success_rate_7d' => null, 'recent_runs' => []];
            if ($row['status'] !== AgentRunStatus::RUNNING->value && $row['status'] !== AgentRunStatus::POSTPONED->value) {
                $stats[$wid]['runs_7d']++;
                if ($row['status'] === AgentRunStatus::FAILED->value) {
                    $stats[$wid]['failed_7d']++;
                }
            }
            if (count($stats[$wid]['recent_runs']) < 5) {
                $stats[$wid]['recent_runs'][] = [
                    'id' => $rid,
                    'kind' => (string) $row['kind'],
                    'status' => (string) $row['status'],
                    'duration_seconds' => $row['duration_seconds'] === null ? null : (int) $row['duration_seconds'],
                    'started_at' => strtotime((string) $row['started_at']) ?: null,
                ];
            }
        }

        foreach ($stats as $wid => &$s) {
            if ($s['runs_7d'] > 0) {
                $s['success_rate_7d'] = round((($s['runs_7d'] - $s['failed_7d']) / $s['runs_7d']) * 100, 1);
            }
        }
        unset($s);

        return $stats;
    }
}
