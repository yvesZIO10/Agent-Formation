<?php

declare(strict_types=1);

namespace Assistant\Application;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Manages organization business roles (`@DAF`, `@Comptable`, `@IT`…),
 * granular SOP access rules (`kb_sop_access`), and live collaborative
 * presence (`kb_sop_presence`).
 */
final class OrganizationRoles
{
    public const COLORS = ['orange', 'blue', 'emerald', 'violet', 'amber', 'rose', 'slate'];
    public const ACCESS_LEVELS = ['read', 'edit', 'manage'];
    public const GRANTEE_TYPES = ['workspace', 'team', 'role', 'user'];

    public function __construct(
        private Connection $db,
        private WorkspaceMembershipRepositoryInterface $memberships,
    ) {
    }

    public static function slugify(string $name): string
    {
        $clean = trim($name);
        if (function_exists('iconv')) {
            $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $clean);
            if (is_string($ascii) && $ascii !== '') {
                $clean = $ascii;
            }
        }
        $slug = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $clean));
        $slug = trim($slug, '-');

        return $slug !== '' ? substr($slug, 0, 72) : 'role';
    }

    /**
     * Returns all organization roles with their assigned members.
     *
     * @return list<array<string,mixed>>
     */
    public function listRoles(WorkspaceEntity $workspace, bool $includeEmails = true): array
    {
        $wsBin = Uuid::fromString((string) $workspace->getId()->getValue())->getBytes();
        $rows = $this->db->fetchAllAssociative(
            'SELECT id, name, slug, color, description, created_at, updated_at
             FROM org_role
             WHERE workspace_id = ?
             ORDER BY name ASC',
            [$wsBin],
        );

        if ($rows === []) {
            return [];
        }

        $memberRows = $this->db->fetchAllAssociative(
            'SELECT rm.role_id, u.id AS user_id, u.first_name, u.last_name, u.email
             FROM org_role_member rm
             INNER JOIN org_role r ON r.id = rm.role_id
             INNER JOIN `user` u ON u.id = rm.user_id
             WHERE r.workspace_id = ?
             ORDER BY u.first_name ASC, u.last_name ASC',
            [$wsBin],
        );

        $membersByRole = [];
        foreach ($memberRows as $m) {
            $rid = Uuid::fromBytes($m['role_id'])->toString();
            $fullName = trim((string) ($m['first_name'] ?? '') . ' ' . (string) ($m['last_name'] ?? ''));
            $membersByRole[$rid][] = [
                'id' => Uuid::fromBytes($m['user_id'])->toString(),
                'name' => $fullName !== '' ? $fullName : ($includeEmails ? (string) ($m['email'] ?? '') : 'Membre'),
                'email' => $includeEmails ? (string) ($m['email'] ?? '') : null,
            ];
        }

        $out = [];
        foreach ($rows as $row) {
            $rid = Uuid::fromBytes($row['id'])->toString();
            $out[] = [
                'id' => $rid,
                'name' => (string) $row['name'],
                'slug' => (string) $row['slug'],
                'color' => (string) ($row['color'] ?: 'orange'),
                'description' => $row['description'] !== null ? (string) $row['description'] : '',
                'members' => $membersByRole[$rid] ?? [],
                'created_at' => (string) $row['created_at'],
                'updated_at' => (string) $row['updated_at'],
            ];
        }

        return $out;
    }

    /**
     * Full lightweight directory for `@` autocomplete and the SOP Share & Access dialog.
     *
     * @return array{roles: list<array<string,mixed>>, teams: list<array<string,mixed>>, members: list<array<string,mixed>>}
     */
    public function directory(WorkspaceEntity $workspace, bool $includeEmails = true): array
    {
        $wsBin = Uuid::fromString((string) $workspace->getId()->getValue())->getBytes();

        $teams = [];
        $teamRows = $this->db->fetchAllAssociative(
            'SELECT t.id, t.name, COUNT(tm.user_id) AS members_count
             FROM team t
             LEFT JOIN team_membership tm ON tm.team_id = t.id
             WHERE t.workspace_id = ?
             GROUP BY t.id, t.name
             ORDER BY t.name ASC',
            [$wsBin],
        );
        foreach ($teamRows as $t) {
            $teams[] = [
                'id' => Uuid::fromBytes($t['id'])->toString(),
                'name' => (string) $t['name'],
                'members_count' => (int) ($t['members_count'] ?? 0),
            ];
        }

        $members = [];
        $seenMembers = [];
        $owner = $workspace->getOwner();
        $ownerIdStr = (string) $owner->getId()->getValue();
        $ownerName = trim((string) $owner->getFirstName()->value . ' ' . (string) $owner->getLastName()->value);
        $members[] = [
            'id' => $ownerIdStr,
            'name' => $ownerName !== '' ? $ownerName : ($includeEmails ? (string) $owner->getEmail()->value : 'Propriétaire'),
            'email' => $includeEmails ? (string) $owner->getEmail()->value : null,
            'workspace_role' => 'owner',
        ];
        $seenMembers[$ownerIdStr] = true;

        $memberRows = $this->db->fetchAllAssociative(
            'SELECT u.id, u.first_name, u.last_name, u.email, wm.role AS workspace_role
             FROM workspace_membership wm
             INNER JOIN `user` u ON u.id = wm.user_id
             WHERE wm.workspace_id = ? AND wm.status = \'active\'
             ORDER BY u.first_name ASC, u.last_name ASC',
            [$wsBin],
        );
        foreach ($memberRows as $m) {
            $mid = Uuid::fromBytes($m['id'])->toString();
            if (isset($seenMembers[$mid])) {
                continue;
            }
            $seenMembers[$mid] = true;
            $fullName = trim((string) ($m['first_name'] ?? '') . ' ' . (string) ($m['last_name'] ?? ''));
            $members[] = [
                'id' => $mid,
                'name' => $fullName !== '' ? $fullName : ($includeEmails ? (string) ($m['email'] ?? '') : 'Membre'),
                'email' => $includeEmails ? (string) ($m['email'] ?? '') : null,
                'workspace_role' => (string) ($m['workspace_role'] ?? 'learner'),
            ];
        }

        return [
            'roles' => $this->listRoles($workspace, $includeEmails),
            'teams' => $teams,
            'members' => $members,
        ];
    }

    /**
     * Creates a new business role in the workspace (or returns the existing one when `upsert: true`).
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public function create(WorkspaceEntity $workspace, array $data): array
    {
        $wsBin = Uuid::fromString((string) $workspace->getId()->getValue())->getBytes();
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80) {
            throw new RuntimeException('Le nom du rôle doit contenir entre 1 et 80 caractères.');
        }

        $slug = self::slugify($name);
        $existing = $this->db->fetchAssociative(
            'SELECT id FROM org_role WHERE workspace_id = ? AND slug = ?',
            [$wsBin, $slug],
        );
        if ($existing) {
            if (!empty($data['upsert'])) {
                return $this->getRole($workspace, Uuid::fromBytes($existing['id'])->toString());
            }
            throw new RuntimeException('Un rôle avec ce nom existe déjà dans l’organisation.');
        }

        $color = (string) ($data['color'] ?? 'orange');
        if (!in_array($color, self::COLORS, true)) {
            $color = 'orange';
        }
        $description = isset($data['description']) ? trim((string) $data['description']) : null;
        if ($description !== null && mb_strlen($description) > 255) {
            $description = mb_substr($description, 0, 255);
        }

        $id = Uuid::uuid7();
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $this->db->insert('org_role', [
            'id' => $id->getBytes(),
            'workspace_id' => $wsBin,
            'name' => $name,
            'slug' => $slug,
            'color' => $color,
            'description' => $description !== '' ? $description : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if (isset($data['member_ids']) && is_array($data['member_ids'])) {
            $this->syncRoleMembers($workspace, $wsBin, $id->getBytes(), $data['member_ids']);
        }

        return $this->getRole($workspace, $id->toString());
    }

    /**
     * Updates a business role's metadata and/or assigned members.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public function update(WorkspaceEntity $workspace, string $roleId, array $data): array
    {
        $wsBin = Uuid::fromString((string) $workspace->getId()->getValue())->getBytes();
        $roleBin = Uuid::fromString($roleId)->getBytes();

        $row = $this->db->fetchAssociative(
            'SELECT * FROM org_role WHERE id = ? AND workspace_id = ?',
            [$roleBin, $wsBin],
        );
        if (!$row) {
            throw new RuntimeException('Rôle introuvable.');
        }

        $updates = ['updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s')];
        if (array_key_exists('name', $data)) {
            $name = trim((string) $data['name']);
            if ($name === '' || mb_strlen($name) > 80) {
                throw new RuntimeException('Le nom du rôle doit contenir entre 1 et 80 caractères.');
            }
            $slug = self::slugify($name);
            $clash = $this->db->fetchOne(
                'SELECT 1 FROM org_role WHERE workspace_id = ? AND slug = ? AND id <> ?',
                [$wsBin, $slug, $roleBin],
            );
            if ($clash) {
                throw new RuntimeException('Un autre rôle porte déjà ce nom.');
            }
            $updates['name'] = $name;
            $updates['slug'] = $slug;
        }
        if (array_key_exists('color', $data)) {
            $color = (string) $data['color'];
            if (in_array($color, self::COLORS, true)) {
                $updates['color'] = $color;
            }
        }
        if (array_key_exists('description', $data)) {
            $desc = trim((string) ($data['description'] ?? ''));
            $updates['description'] = $desc !== '' ? mb_substr($desc, 0, 255) : null;
        }

        $this->db->update('org_role', $updates, ['id' => $roleBin, 'workspace_id' => $wsBin]);

        if (isset($data['member_ids']) && is_array($data['member_ids'])) {
            $this->syncRoleMembers($workspace, $wsBin, $roleBin, $data['member_ids']);
        }

        return $this->getRole($workspace, $roleId);
    }

    public function delete(WorkspaceEntity $workspace, string $roleId): void
    {
        $wsBin = Uuid::fromString((string) $workspace->getId()->getValue())->getBytes();
        $roleBin = Uuid::fromString($roleId)->getBytes();

        $this->db->transactional(function () use ($wsBin, $roleBin): void {
            $owned = $this->db->fetchOne(
                'SELECT 1 FROM org_role WHERE id = ? AND workspace_id = ?',
                [$roleBin, $wsBin],
            );
            if ($owned === false) {
                return;
            }
            $this->db->delete('org_role_member', ['role_id' => $roleBin]);
            $this->db->executeStatement(
                'DELETE FROM kb_sop_access WHERE workspace_id = ? AND grantee_type = \'role\' AND grantee_id = ?',
                [$wsBin, $roleBin],
            );
            $this->db->delete('org_role', ['id' => $roleBin, 'workspace_id' => $wsBin]);
        });
    }

    /**
     * Resolves a user's effective permission level on a SOP (`manage` > `edit` > `read` > `none`).
     * Someone outside the company (`$workspaceRole` null, e.g. a marketplace buyer) gets `none`.
     */
    public function resolveSopAccess(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $sopId,
        ?string $workspaceRole,
        ?string $createdByBin,
        bool $learnerVisible,
        int $publishedVersion,
    ): string {
        if ($workspaceRole === null || trim($workspaceRole) === '') {
            return 'none';
        }
        $isCreator = in_array($workspaceRole, ['owner', 'admin', 'creator'], true);
        if (in_array($workspaceRole, ['owner', 'admin'], true)) {
            return 'manage';
        }

        $userBin = Uuid::fromString((string) $user->getId()->getValue())->getBytes();
        if ($isCreator && $createdByBin !== null && $createdByBin === $userBin) {
            return 'manage';
        }

        $wsBin = Uuid::fromString((string) $workspace->getId()->getValue())->getBytes();
        $sopBin = Uuid::fromString($sopId)->getBytes();

        $rules = $this->db->fetchAllAssociative(
            'SELECT grantee_type, grantee_id, level FROM kb_sop_access WHERE kb_item_id = ? AND workspace_id = ?',
            [$sopBin, $wsBin],
        );

        // Creators default to collaborative edit access if no restrictive rules exist yet (backwards compatibility).
        $best = $workspaceRole === 'creator' && $rules === [] ? 2 : 0;
        if ($learnerVisible && $publishedVersion > 0) {
            $best = max($best, 1);
        }

        if ($rules !== []) {
            $userTeamBins = $this->db->fetchFirstColumn(
                'SELECT team_id FROM team_membership WHERE workspace_id = ? AND user_id = ?',
                [$wsBin, $userBin],
            );
            $userRoleBins = $this->db->fetchFirstColumn(
                'SELECT rm.role_id FROM org_role_member rm INNER JOIN org_role r ON r.id = rm.role_id WHERE r.workspace_id = ? AND rm.user_id = ?',
                [$wsBin, $userBin],
            );

            foreach ($rules as $rule) {
                $rank = match ((string) $rule['level']) {
                    'manage' => 3,
                    'edit' => 2,
                    'read' => 1,
                    default => 0,
                };
                if ($rank <= $best) {
                    continue;
                }
                $type = (string) $rule['grantee_type'];
                $gid = $rule['grantee_id'];
                $matches = match ($type) {
                    'workspace' => true,
                    'user' => $gid !== null && $gid === $userBin,
                    'team' => $gid !== null && in_array($gid, $userTeamBins, true),
                    'role' => $gid !== null && in_array($gid, $userRoleBins, true),
                    default => false,
                };
                if ($matches) {
                    $best = $rank;
                }
            }
        }

        // Learners can collaborate (`edit`) when explicitly invited, never manage, publish or delete.
        if (!$isCreator && $best > 2) {
            $best = 2;
        }

        return match ($best) {
            3 => 'manage',
            2 => 'edit',
            1 => 'read',
            default => 'none',
        };
    }

    /**
     * The items this person may not read, or not change: the one guard of everything that opens the knowledge base
     * for someone (an item, its file, the list, the search, the agent). They are processes, and the pictures
     * imported with them. Without rules a process is open to every creator, so only those that have some are
     * looked at for them.
     *
     * @param ?UserEntity $person Null when the application acts for itself: nothing is closed to it.
     * @param 'read'|'edit' $need
     * @return list<string> Their ids, in bytes
     */
    public function closedItems(WorkspaceEntity $workspace, ?UserEntity $person, string $need = 'read'): array
    {
        if ($person === null) {
            return [];
        }
        $role = $this->memberships->roleOf($workspace, $person);
        if ($role?->canManage() === true) {
            return [];
        }

        $wid = $workspace->getId()->getValue()->getBytes();
        $rows = $this->db->fetchAllAssociative(
            "SELECT id, created_by, learner_visible, published_version FROM kb_item i WHERE workspace_id = ? AND kind = 'sop'"
            . ($role?->value === 'creator' ? ' AND EXISTS (SELECT 1 FROM kb_sop_access a WHERE a.kb_item_id = i.id AND a.workspace_id = i.workspace_id)' : ''),
            [$wid],
            [ParameterType::BINARY],
        );
        $refused = $need === 'read' ? ['none'] : ['none', 'read'];
        $closed = array_values(array_column(array_filter($rows, fn(array $row): bool => in_array($this->resolveSopAccess(
            $workspace,
            $person,
            Uuid::fromBytes($row['id'])->toString(),
            $role?->value,
            is_string($row['created_by']) ? $row['created_by'] : null,
            (bool) $row['learner_visible'],
            (int) $row['published_version'],
        ), $refused, true)), 'id'));

        // A picture follows its process; once that one is deleted, it stays with whoever imported it. It is still
        // read where it was shared with the learners, or placed in a process this person reads.
        $pictures = $this->db->fetchFirstColumn(
            'SELECT p.id FROM kb_item p WHERE p.workspace_id = ? AND p.sop_id IS NOT NULL'
            . ' AND (p.sop_id IN (?) OR (NOT (p.created_by <=> ?) AND NOT EXISTS (SELECT 1 FROM kb_item s WHERE s.id = p.sop_id)))'
            . ($need === 'read'
                ? " AND p.learner_visible = 0 AND NOT EXISTS (SELECT 1 FROM kb_item d WHERE d.workspace_id = p.workspace_id AND d.kind = 'sop' AND d.id NOT IN (?)"
                    . " AND CONCAT_WS(' ', d.extracted_text, d.draft_text, d.draft_deck, d.published_deck) LIKE CONCAT('%', BIN_TO_UUID(p.id), '%'))"
                : ''),
            [$wid, $closed ?: [''], $person->getId()->getValue()->getBytes(), ...($need === 'read' ? [$closed ?: ['']] : [])],
            [ParameterType::BINARY, ArrayParameterType::BINARY, ParameterType::BINARY, ArrayParameterType::BINARY],
        );

        return [...$closed, ...$pictures];
    }

    /**
     * Lists hydrated access rules for a SOP.
     *
     * @return list<array<string,mixed>>
     */
    public function listSopAccess(WorkspaceEntity $workspace, string $sopId): array
    {
        $wsBin = Uuid::fromString((string) $workspace->getId()->getValue())->getBytes();
        $sopBin = Uuid::fromString($sopId)->getBytes();

        $rows = $this->db->fetchAllAssociative(
            'SELECT id, grantee_type, grantee_id, level, created_at
             FROM kb_sop_access
             WHERE kb_item_id = ? AND workspace_id = ?
             ORDER BY FIELD(grantee_type, \'workspace\', \'role\', \'team\', \'user\'), created_at ASC',
            [$sopBin, $wsBin],
        );

        if ($rows === []) {
            return [];
        }

        $dir = $this->directory($workspace);
        $roleMap = [];
        foreach ($dir['roles'] as $r) {
            $roleMap[$r['id']] = $r;
        }
        $teamMap = [];
        foreach ($dir['teams'] as $t) {
            $teamMap[$t['id']] = $t;
        }
        $memberMap = [];
        foreach ($dir['members'] as $m) {
            $memberMap[$m['id']] = $m;
        }

        $out = [];
        foreach ($rows as $row) {
            $type = (string) $row['grantee_type'];
            $gid = $row['grantee_id'] !== null ? Uuid::fromBytes($row['grantee_id'])->toString() : null;
            $label = 'Toute l’organisation';
            $sub = null;
            $color = null;

            if ($type === 'role' && $gid !== null) {
                $r = $roleMap[$gid] ?? null;
                if (!$r) {
                    continue;
                }
                $label = '@' . $r['name'];
                $color = $r['color'];
                $count = count($r['members']);
                $sub = $count . ' membre' . ($count > 1 ? 's' : '');
            } elseif ($type === 'team' && $gid !== null) {
                $t = $teamMap[$gid] ?? null;
                if (!$t) {
                    continue;
                }
                $label = $t['name'];
                $sub = $t['members_count'] . ' membre' . ($t['members_count'] > 1 ? 's' : '');
            } elseif ($type === 'user' && $gid !== null) {
                $m = $memberMap[$gid] ?? null;
                if (!$m) {
                    continue;
                }
                $label = $m['name'];
                $sub = $m['email'];
            }

            $out[] = [
                'id' => Uuid::fromBytes($row['id'])->toString(),
                'grantee_type' => $type,
                'grantee_id' => $gid,
                'level' => (string) $row['level'],
                'label' => $label,
                'subtitle' => $sub,
                'color' => $color,
            ];
        }

        return $out;
    }

    /**
     * Atomically replaces all access rules for a SOP.
     *
     * @param array<int,mixed> $rules Decoded JSON: each rule is checked below.
     * @return list<array<string,mixed>>
     */
    public function replaceSopAccess(WorkspaceEntity $workspace, string $sopId, array $rules): array
    {
        $wsBin = Uuid::fromString((string) $workspace->getId()->getValue())->getBytes();
        $sopBin = Uuid::fromString($sopId)->getBytes();
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        $this->db->delete('kb_sop_access', ['kb_item_id' => $sopBin, 'workspace_id' => $wsBin]);

        $seen = [];
        foreach ($rules as $rawRule) {
            if (is_object($rawRule)) {
                $rule = (array) $rawRule;
            } elseif (is_array($rawRule)) {
                $rule = $rawRule;
            } else {
                continue;
            }
            $type = (string) ($rule['grantee_type'] ?? '');
            $level = (string) ($rule['level'] ?? 'read');
            if (!in_array($type, self::GRANTEE_TYPES, true) || !in_array($level, self::ACCESS_LEVELS, true)) {
                continue;
            }
            $gidStr = $type === 'workspace' ? null : trim((string) ($rule['grantee_id'] ?? ''));
            if ($type !== 'workspace' && ($gidStr === '' || !Uuid::isValid($gidStr))) {
                continue;
            }
            $dedupeKey = $type . ':' . ($gidStr ?? 'all');
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $this->db->insert('kb_sop_access', [
                'id' => Uuid::uuid7()->getBytes(),
                'kb_item_id' => $sopBin,
                'workspace_id' => $wsBin,
                'grantee_type' => $type,
                'grantee_id' => $gidStr !== null ? Uuid::fromString($gidStr)->getBytes() : null,
                'level' => $level,
                'created_at' => $now,
            ]);
        }

        return $this->listSopAccess($workspace, $sopId);
    }

    /**
     * Updates the current user's live presence on a SOP and returns all active collaborators.
     *
     * @return list<array{user_id: string, name: string, mode: string, is_self: bool}>
     */
    public function touchPresence(string $sopId, UserEntity $user, string $mode = 'read'): array
    {
        $sopBin = Uuid::fromString($sopId)->getBytes();
        $userIdStr = (string) $user->getId()->getValue();
        $userBin = Uuid::fromString($userIdStr)->getBytes();
        $name = trim((string) $user->getFirstName()->value . ' ' . (string) $user->getLastName()->value);
        if ($name === '') {
            $name = (string) $user->getEmail()->value;
        }
        $cleanMode = $mode === 'edit' ? 'edit' : 'read';
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $cutoff = (new DateTimeImmutable('-18 seconds'))->format('Y-m-d H:i:s');

        $this->db->executeStatement(
            'INSERT INTO kb_sop_presence (kb_item_id, user_id, user_name, mode, last_seen_at)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE user_name = VALUES(user_name), mode = VALUES(mode), last_seen_at = VALUES(last_seen_at)',
            [$sopBin, $userBin, $name, $cleanMode, $now],
        );

        $rows = $this->db->fetchAllAssociative(
            'SELECT user_id, user_name, mode
             FROM kb_sop_presence
             WHERE kb_item_id = ? AND last_seen_at >= ?
             ORDER BY last_seen_at DESC',
            [$sopBin, $cutoff],
        );

        $out = [];
        foreach ($rows as $row) {
            $uid = Uuid::fromBytes($row['user_id'])->toString();
            $out[] = [
                'user_id' => $uid,
                'name' => (string) $row['user_name'],
                'mode' => (string) $row['mode'],
                'is_self' => $uid === $userIdStr,
            ];
        }

        return $out;
    }

    /**
     * Compact summary of organization roles for the SOP AI Interviewer system prompt.
     */
    public function rolesPromptSummary(WorkspaceEntity $workspace): string
    {
        $roles = $this->listRoles($workspace);
        if ($roles === []) {
            return '';
        }
        $parts = [];
        foreach ($roles as $r) {
            $parts[] = '@' . $r['name'] . ($r['description'] !== '' ? ' (' . $r['description'] . ')' : '');
        }

        return 'Rôles métier officiels de l’organisation (utilise la notation @NomDuRôle quand tu cites un rôle dans le SOP) : ' . implode(', ', $parts) . '.';
    }

    /**
     * @return array<string,mixed>
     */
    private function getRole(WorkspaceEntity $workspace, string $roleId): array
    {
        foreach ($this->listRoles($workspace) as $r) {
            if ($r['id'] === $roleId) {
                return $r;
            }
        }
        throw new RuntimeException('Rôle introuvable.');
    }

    /**
     * @param list<mixed> $memberIds
     */
    private function syncRoleMembers(WorkspaceEntity $workspace, string $wsBin, string $roleBin, array $memberIds): void
    {
        $this->db->delete('org_role_member', ['role_id' => $roleBin]);
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $ownerIdStr = (string) $workspace->getOwner()->getId()->getValue();
        $seen = [];

        foreach ($memberIds as $uid) {
            $uidStr = trim((string) $uid);
            if ($uidStr === '' || !Uuid::isValid($uidStr) || isset($seen[$uidStr])) {
                continue;
            }
            $uBin = Uuid::fromString($uidStr)->getBytes();
            $inWs = $uidStr === $ownerIdStr || (bool) $this->db->fetchOne(
                'SELECT 1 FROM workspace_membership WHERE workspace_id = ? AND user_id = ? AND status = \'active\'',
                [$wsBin, $uBin],
            );
            if (!$inWs) {
                continue;
            }
            $seen[$uidStr] = true;
            $this->db->insert('org_role_member', [
                'role_id' => $roleBin,
                'user_id' => $uBin,
                'created_at' => $now,
            ]);
        }
    }
}
