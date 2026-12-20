<?php

declare(strict_types=1);

namespace Workspace\Application;

use Agent\Application\WorkstationRevocation;
use Billing\Application\Services\PlanEntitlements;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Learning\Application\OnboardingRules;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use User\Application\Commands\CreateUserCommand;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Role;
use Workspace\Domain\Entities\McpTokenEntity;
use Workspace\Domain\Entities\ScimTokenEntity;
use Workspace\Domain\Entities\TeamEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Entities\WorkspaceMembershipEntity;
use Workspace\Domain\Entities\WorkspaceSsoConfigEntity;
use Workspace\Domain\ValueObjects\Name;
use Workspace\Domain\ValueObjects\WorkspaceMembershipOrigin;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;
use Workspace\Domain\ValueObjects\WorkspaceMembershipStatus;

/**
 * Lot 14, PR 14.3: SCIM 2.0 (RFC 7643 / RFC 7644) provisioning service (Enterprise tier).
 * - Bearer tokens hashed with SHA-256 and verified in constant time (`hash_equals`).
 * - Reversible user deactivation (`suspend()`) preserving all compliance history & certificates.
 * - Automatic idempotent C3 onboarding rule execution on user creation & group membership sync.
 */
final class ScimService
{
    public const SCHEMA_USER = 'urn:ietf:params:scim:schemas:core:2.0:User';
    public const SCHEMA_GROUP = 'urn:ietf:params:scim:schemas:core:2.0:Group';
    public const SCHEMA_LIST = 'urn:ietf:params:scim:api:messages:2.0:ListResponse';
    public const SCHEMA_ERROR = 'urn:ietf:params:scim:api:messages:2.0:Error';
    public const SCHEMA_SPC = 'urn:ietf:params:scim:schemas:core:2.0:ServiceProviderConfig';

    public function __construct(
        private EntityManagerInterface $em,
        private PlanEntitlements $entitlements,
        private Dispatcher $dispatcher,
        private OnboardingRules $onboardingRules,
        private WorkspaceScope $scope,
        private ?WorkstationRevocation $workstations = null,
    ) {
    }

    /** @return array{entitled:bool,required_tier:string,tokens:list<array<string,mixed>>} */
    public function listTokens(WorkspaceEntity $workspace): array
    {
        $rows = $this->em->getRepository(ScimTokenEntity::class)->findBy(
            ['workspace' => $workspace],
            ['createdAt' => 'DESC'],
            50,
        );

        return [
            'entitled' => $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_SCIM),
            'required_tier' => PlanEntitlements::requiredTierFor(PlanEntitlements::FEATURE_SCIM),
            'tokens' => array_map(static fn(ScimTokenEntity $t): array => [
                'id' => (string) $t->getId(),
                'label' => $t->getLabel(),
                'prefix' => $t->getTokenPrefix(),
                'created_at' => $t->getCreatedAt()->getTimestamp(),
                'last_used_at' => $t->getLastUsedAt()?->getTimestamp(),
                'revoked_at' => $t->getRevokedAt()?->getTimestamp(),
                'revoked' => $t->isRevoked(),
            ], $rows),
        ];
    }

    /**
     * Generates a new SCIM bearer token (Enterprise tier). Raw secret is returned ONCE.
     *
     * @return array{id:string,label:string,prefix:string,token:string,created_at:int}
     */
    public function createToken(WorkspaceEntity $workspace, UserEntity $actor, string $label): array
    {
        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_SCIM);

        $raw = 'dbx_scim_' . bin2hex(random_bytes(24));
        $hash = hash('sha256', $raw);
        $prefix = substr($raw, 0, 16) . '…';

        $entity = new ScimTokenEntity($workspace, $actor, $label, $hash, $prefix);
        $this->em->persist($entity);
        $this->em->flush();

        return [
            'id' => (string) $entity->getId(),
            'label' => $entity->getLabel(),
            'prefix' => $entity->getTokenPrefix(),
            'token' => $raw,
            'created_at' => $entity->getCreatedAt()->getTimestamp(),
        ];
    }

    public function revokeToken(WorkspaceEntity $workspace, string $tokenId): void
    {
        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_SCIM);
        if (!Uuid::isValid($tokenId)) {
            throw new InvalidArgumentException('Jeton SCIM introuvable.');
        }
        $entity = $this->em->find(ScimTokenEntity::class, new Id($tokenId));
        if ($entity === null || !$entity->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new InvalidArgumentException('Jeton SCIM introuvable.');
        }
        $entity->revoke();
        $this->em->flush();
    }

    /**
     * Authenticates a SCIM Bearer token in constant time and verifies Enterprise entitlement.
     * Returns null when missing, invalid, or revoked.
     */
    public function authenticateBearer(?string $authHeader): ?WorkspaceEntity
    {
        if ($authHeader === null || !preg_match('/\ABearer\s+(\S+)\z/i', trim($authHeader), $m)) {
            return null;
        }
        $raw = trim($m[1]);
        if ($raw === '' || strlen($raw) < 16) {
            return null;
        }
        $hash = hash('sha256', $raw);
        /** @var ?ScimTokenEntity $token */
        $token = $this->scope->global(fn() => $this->em->getRepository(ScimTokenEntity::class)->findOneBy(['tokenHash' => $hash]));
        if ($token === null || $token->isRevoked() || !hash_equals($token->getTokenHash(), $hash)) {
            return null;
        }

        $workspace = $token->getWorkspace();
        $this->scope->enterAsWorkstation($workspace);
        if (!$this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_SCIM)) {
            return null;
        }

        $token->touchLastUsed();
        $this->em->flush();

        return $workspace;
    }

    /** @return array<string,mixed> */
    public function listUsers(WorkspaceEntity $workspace, int $startIndex = 1, int $count = 50, ?string $filter = null): array
    {
        $startIndex = max(1, $startIndex);
        $count = max(1, min(100, $count));

        $memberships = $this->em->getRepository(WorkspaceMembershipEntity::class)->findBy(
            ['workspace' => $workspace],
            ['createdAt' => 'ASC'],
        );

        $filterEmail = null;
        if ($filter !== null && preg_match('/(?:userName|emails\.value)\s+eq\s+"([^"]+)"/i', $filter, $m) === 1) {
            $filterEmail = strtolower(trim($m[1]));
        }

        $filtered = [];
        foreach ($memberships as $m) {
            if ($filterEmail !== null && strtolower($m->getUser()->getEmail()->value) !== $filterEmail) {
                continue;
            }
            $filtered[] = $this->scimUserResource($m);
        }

        $total = count($filtered);
        $slice = array_slice($filtered, $startIndex - 1, $count);

        return [
            'schemas' => [self::SCHEMA_LIST],
            'totalResults' => $total,
            'startIndex' => $startIndex,
            'itemsPerPage' => count($slice),
            'Resources' => array_values($slice),
        ];
    }

    /** @return array<string,mixed> */
    public function getUser(WorkspaceEntity $workspace, string $userId): array
    {
        $membership = $this->findMembership($workspace, $userId);

        return $this->scimUserResource($membership);
    }

    /**
     * Provisions or reactivates a user in `$workspace` via SCIM 2.0 and runs C3 onboarding rules idempotently.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function createUser(WorkspaceEntity $workspace, array $payload): array
    {
        $emailStr = $this->extractEmail($payload);
        if ($emailStr === '') {
            throw new InvalidArgumentException('userName ou emails[0].value requis.');
        }

        $name = is_array($payload['name'] ?? null) ? $payload['name'] : [];
        $first = trim((string) ($name['givenName'] ?? ''));
        $last = trim((string) ($name['familyName'] ?? ''));
        if ($first === '' && is_string($payload['displayName'] ?? null)) {
            $parts = preg_split('/\s+/', trim($payload['displayName']), 2);
            $first = is_array($parts) && isset($parts[0]) && $parts[0] !== '' ? $parts[0] : 'Membre';
            $last = $last !== '' ? $last : (is_array($parts) && isset($parts[1]) && $parts[1] !== '' ? $parts[1] : 'SCIM');
        }
        if ($first === '') {
            $first = 'Membre';
        }
        if ($last === '') {
            $last = 'SCIM';
        }
        $active = !array_key_exists('active', $payload) || self::parseScimBool($payload['active'], true);

        // Only an address of a domain the company proved (SSO settings): an outside account is never
        // attached, nor its name read back, nor an account made for a stranger's address.
        $config = $this->em->getRepository(WorkspaceSsoConfigEntity::class)->findOneBy(['workspace' => $workspace]);
        $domain = substr((string) strrchr(strtolower($emailStr), '@'), 1);
        if ($config === null || !in_array($domain, $config->provenDomains(), true)) {
            throw new InvalidArgumentException('Cette adresse n’est pas dans un domaine vérifié de l’espace de travail : ajoutez son domaine dans les réglages SSO.');
        }

        $isNewUser = false;
        $normalizedEmail = strtolower($emailStr);
        $allowedDomains = $config->getAllowedDomains();
        $user = $this->em->getRepository(UserEntity::class)->findOneBy(['email.value' => $normalizedEmail]);
        if ($user !== null && !$user->hasVerifiedContactEmail()) {
            // Whoever opened it never proved the mailbox: attached, it would let them in.
            throw new InvalidArgumentException('Un compte existe déjà avec cette adresse, non confirmée : la personne doit d’abord confirmer son adresse e-mail.');
        }
        $membership = $user === null ? null : $this->em->getRepository(WorkspaceMembershipEntity::class)->findOneBy([
            'workspace' => $workspace,
            'user' => $user,
        ]);
        // The owner already holds a seat; anyone else joining or coming back takes one.
        $isOwner = $user !== null && $workspace->getOwner()->getId()->equals($user->getId());
        if ($active && !$isOwner && $membership?->isActive() !== true) {
            $this->assertSeatFor($workspace, $membership?->getRole() ?? WorkspaceMembershipRole::LEARNER);
        }
        if ($user === null) {
            if ($active && !$workspace->canProvisionSeat(WorkspaceMembershipRole::LEARNER)) {
                throw new InvalidArgumentException('Aucun siège apprenant disponible pour provisionner cet utilisateur.');
            }
            $cmd = new CreateUserCommand($normalizedEmail, $first, $last);
            $cmd->setIsEmailVerified(true);
            /** @var UserEntity $user */
            $user = $this->dispatcher->dispatch($cmd);
            $isNewUser = true;
        }

        if ($workspace->getOwner()->getId()->equals($user->getId())) {
            if (!$active) {
                throw new InvalidArgumentException('Le propriétaire de l’espace de travail ne peut pas être suspendu via SCIM.');
            }

            return $this->scimOwnerResource($user);
        }

        if ($membership === null) {
            // Cross-tenant protection: refuse silent attachment of platform admins or users belonging to another company unless domain is explicitly owned via SSO config.
            if ($user->getRole() === Role::ADMIN || ($allowedDomains === [] && $this->hasOtherActiveWorkspaceMembership($user, $workspace))) {
                throw new InvalidArgumentException('Cet utilisateur appartient déjà à une autre organisation et doit être invité explicitement.');
            }
            if ($active && !$workspace->canProvisionSeat(WorkspaceMembershipRole::LEARNER)) {
                throw new InvalidArgumentException('Aucun siège apprenant disponible pour provisionner cet utilisateur.');
            }
            $membership = new WorkspaceMembershipEntity(
                $workspace,
                $user,
                WorkspaceMembershipRole::LEARNER,
                WorkspaceMembershipOrigin::SCIM,
            );
            $this->em->persist($membership);
        } elseif ($active && !$membership->isActive() && !$workspace->canProvisionSeat($membership->getRole())) {
            throw new InvalidArgumentException('Aucun siège disponible pour réactiver cet utilisateur.');
        }

        if ($isNewUser) {
            $user->setCurrentWorkspace($workspace);
        }

        if ($active) {
            $membership->synchronizeRole($membership->getRole());
        } else {
            $membership->suspend();
            $this->revokeUserCredentials($workspace, $user);
        }
        $this->em->flush();

        if ($active) {
            $this->onboardingRules->applyForUser($workspace, $user, null);
        }

        return $this->scimUserResource($membership);
    }

    /**
     * Replaces or patches a SCIM user (`active: false` triggers reversible `suspend()`).
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function updateUser(WorkspaceEntity $workspace, string $userId, array $payload): array
    {
        if (Uuid::isValid($userId) && $workspace->getOwner()->getId()->equals(new Id($userId))) {
            $incomingActive = null;
            if (array_key_exists('active', $payload)) {
                $incomingActive = self::parseScimBool($payload['active'], true);
            } elseif (isset($payload['Operations']) && is_array($payload['Operations'])) {
                foreach ($payload['Operations'] as $op) {
                    if (is_array($op) && strtolower(trim((string) ($op['path'] ?? ''))) === 'active') {
                        $incomingActive = self::parseScimBool($op['value'] ?? true, true);
                    }
                }
            }
            if ($incomingActive === false) {
                throw new InvalidArgumentException('Le propriétaire de l’espace de travail ne peut pas être suspendu via SCIM.');
            }
        }

        $membership = $this->findMembership($workspace, $userId);
        $user = $membership->getUser();

        // Support RFC 7644 PATCH Operations[] as well as direct PUT body.
        $active = null;
        $given = null;
        $family = null;

        if (isset($payload['Operations']) && is_array($payload['Operations'])) {
            foreach ($payload['Operations'] as $op) {
                if (!is_array($op)) {
                    continue;
                }
                $path = strtolower(trim((string) ($op['path'] ?? '')));
                $val = $op['value'] ?? null;
                if ($path === 'active' || ($path === '' && is_array($val) && array_key_exists('active', $val))) {
                    $rawActive = $path === 'active' ? $val : $val['active'];
                    $active = self::parseScimBool($rawActive, true);
                }
                if ($path === 'name.givenname' && is_string($val)) {
                    $given = trim($val);
                }
                if ($path === 'name.familyname' && is_string($val)) {
                    $family = trim($val);
                }
                if ($path === '' && is_array($val) && is_array($val['name'] ?? null)) {
                    if (is_string($val['name']['givenName'] ?? null)) {
                        $given = trim($val['name']['givenName']);
                    }
                    if (is_string($val['name']['familyName'] ?? null)) {
                        $family = trim($val['name']['familyName']);
                    }
                }
            }
        } else {
            if (array_key_exists('active', $payload)) {
                $active = self::parseScimBool($payload['active'], true);
            }
            if (is_array($payload['name'] ?? null)) {
                if (is_string($payload['name']['givenName'] ?? null)) {
                    $given = trim($payload['name']['givenName']);
                }
                if (is_string($payload['name']['familyName'] ?? null)) {
                    $family = trim($payload['name']['familyName']);
                }
            }
        }

        if ($active === false && $workspace->getOwner()->getId()->equals($user->getId())) {
            throw new InvalidArgumentException('Le propriétaire de l’espace de travail ne peut pas être suspendu via SCIM.');
        }

        // Cross-tenant profile protection: only mutate global UserEntity name if SCIM-provisioned and exclusive to this workspace.
        if (($given !== null && $given !== '') || ($family !== null && $family !== '')) {
            $canMutateGlobalProfile = $membership->getOrigin() === WorkspaceMembershipOrigin::SCIM
                && !$this->hasOtherActiveWorkspaceMembership($user, $workspace);
            if ($canMutateGlobalProfile) {
                if ($given !== null && $given !== '') {
                    $user->setFirstName(new FirstName($given));
                }
                if ($family !== null && $family !== '') {
                    $user->setLastName(new LastName($family));
                }
            }
        }

        if ($active === false) {
            // Reversible deactivation: preserves all enrollments, certificates, and audit history.
            $membership->suspend();
            $this->revokeUserCredentials($workspace, $user);
        } elseif ($active === true) {
            if (!$membership->isActive()) {
                $this->assertSeatFor($workspace, $membership->getRole());
            }
            $membership->synchronizeRole($membership->getRole());
        }

        $this->em->flush();

        if ($active === true) {
            $this->onboardingRules->applyForUser($workspace, $user, null);
        }

        return $this->scimUserResource($membership);
    }

    /**
     * SCIM DELETE /Users/{id}: performs reversible deactivation (`suspend()`) so compliance history is never lost.
     */
    public function deactivateUser(WorkspaceEntity $workspace, string $userId): void
    {
        if (Uuid::isValid($userId) && $workspace->getOwner()->getId()->equals(new Id($userId))) {
            throw new InvalidArgumentException('Le propriétaire de l’espace de travail ne peut pas être suspendu via SCIM.');
        }
        $membership = $this->findMembership($workspace, $userId);
        $membership->suspend();
        $this->revokeUserCredentials($workspace, $membership->getUser());
        $this->em->flush();
    }

    /**
     * RFC 7643 §5: ServiceProviderConfig discovery document (required by Entra ID & Okta test connections).
     *
     * @return array<string,mixed>
     */
    public function serviceProviderConfig(): array
    {
        return [
            'schemas' => [self::SCHEMA_SPC],
            'patch' => ['supported' => true],
            'bulk' => ['supported' => false, 'maxOperations' => 0, 'maxPayloadSize' => 0],
            'filter' => ['supported' => true, 'maxResults' => 100],
            'changePassword' => ['supported' => false],
            'sort' => ['supported' => false],
            'etag' => ['supported' => false],
            'authenticationSchemes' => [
                [
                    'type' => 'oauthbearertoken',
                    'name' => 'OAuth Bearer Token',
                    'description' => 'Authentication scheme using a workspace-scoped SCIM Bearer token.',
                    'primary' => true,
                ],
            ],
        ];
    }

    /**
     * Replaces a SCIM Group (`PUT /scim/v2/Groups/{id}`) including `displayName` and full `members` set.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function replaceGroup(WorkspaceEntity $workspace, string $groupId, array $payload): array
    {
        $team = $this->findTeam($workspace, $groupId);
        if (is_string($payload['displayName'] ?? null) && trim($payload['displayName']) !== '') {
            $team->rename(new Name(trim($payload['displayName'])));
        }
        $addedUsers = $this->syncGroupMembers(
            $workspace,
            $team,
            is_array($payload['members'] ?? null) ? $payload['members'] : [],
            'replace',
        );
        $this->em->flush();

        foreach ($addedUsers as $u) {
            $this->onboardingRules->applyForUser($workspace, $u, $team);
        }

        return $this->scimGroupResource($team);
    }

    /** @return array<string,mixed> */
    public function listGroups(WorkspaceEntity $workspace, int $startIndex = 1, int $count = 50, ?string $filter = null): array
    {
        $startIndex = max(1, $startIndex);
        $count = max(1, min(100, $count));

        $teams = $this->em->getRepository(TeamEntity::class)->findBy(
            ['workspace' => $workspace],
            ['createdAt' => 'ASC'],
        );

        $filterName = null;
        if ($filter !== null && preg_match('/displayName\s+eq\s+"([^"]+)"/i', $filter, $m) === 1) {
            $filterName = strtolower(trim($m[1]));
        }

        $filtered = [];
        foreach ($teams as $team) {
            if ($filterName !== null && strtolower($team->getName()->value) !== $filterName) {
                continue;
            }
            $filtered[] = $this->scimGroupResource($team);
        }

        $total = count($filtered);
        $slice = array_slice($filtered, $startIndex - 1, $count);

        return [
            'schemas' => [self::SCHEMA_LIST],
            'totalResults' => $total,
            'startIndex' => $startIndex,
            'itemsPerPage' => count($slice),
            'Resources' => array_values($slice),
        ];
    }

    /** @return array<string,mixed> */
    public function getGroup(WorkspaceEntity $workspace, string $groupId): array
    {
        return $this->scimGroupResource($this->findTeam($workspace, $groupId));
    }

    /**
     * Creates a SCIM Group mapped to a workspace `TeamEntity` and applies C3 onboarding rules to added members.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function createGroup(WorkspaceEntity $workspace, array $payload): array
    {
        $displayName = trim((string) ($payload['displayName'] ?? ''));
        if ($displayName === '') {
            throw new InvalidArgumentException('displayName requis.');
        }

        $team = $this->em->getRepository(TeamEntity::class)->findOneBy([
            'workspace' => $workspace,
            'name.value' => $displayName,
        ]);
        if ($team === null) {
            $team = new TeamEntity($workspace, new Name($displayName));
            $this->em->persist($team);
        }

        $addedUsers = $this->syncGroupMembers($workspace, $team, is_array($payload['members'] ?? null) ? $payload['members'] : [], 'add');
        $this->em->flush();

        foreach ($addedUsers as $u) {
            $this->onboardingRules->applyForUser($workspace, $u, $team);
        }

        return $this->scimGroupResource($team);
    }

    /**
     * Patches a SCIM Group (`displayName` rename, `members` add/remove/replace) and triggers C3 onboarding rules.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function patchGroup(WorkspaceEntity $workspace, string $groupId, array $payload): array
    {
        $team = $this->findTeam($workspace, $groupId);
        $addedUsers = [];

        $ops = is_array($payload['Operations'] ?? null) ? $payload['Operations'] : [];
        foreach ($ops as $op) {
            if (!is_array($op)) {
                continue;
            }
            $action = strtolower(trim((string) ($op['op'] ?? 'replace')));
            $path = strtolower(trim((string) ($op['path'] ?? '')));
            $val = $op['value'] ?? null;

            if ($path === 'displayname' && is_string($val) && trim($val) !== '') {
                $team->rename(new Name(trim($val)));
                continue;
            }
            if ($path === 'members' || str_starts_with($path, 'members[')) {
                if ($action === 'remove' && preg_match('/value\s+eq\s+"([^"]+)"/i', $path, $m) === 1) {
                    $this->removeMemberById($team, $m[1]);
                } elseif (is_array($val)) {
                    $newlyAdded = $this->syncGroupMembers($workspace, $team, $val, $action);
                    foreach ($newlyAdded as $u) {
                        $addedUsers[(string) $u->getId()] = $u;
                    }
                }
            }
        }

        $this->em->flush();

        foreach ($addedUsers as $u) {
            $this->onboardingRules->applyForUser($workspace, $u, $team);
        }

        return $this->scimGroupResource($team);
    }

    public function deleteGroup(WorkspaceEntity $workspace, string $groupId): void
    {
        $team = $this->findTeam($workspace, $groupId);
        $this->em->remove($team);
        $this->em->flush();
    }

    /**
     * @param array<mixed> $members
     * @return list<UserEntity>
     */
    private function syncGroupMembers(
        WorkspaceEntity $workspace,
        TeamEntity $team,
        array $members,
        string $mode,
    ): array {
        $ids = [];
        foreach ($members as $entry) {
            $val = is_array($entry) ? ($entry['value'] ?? null) : null;
            if (is_string($val) && Uuid::isValid($val)) {
                $ids[$val] = $val;
            }
        }

        if ($mode === 'remove') {
            foreach ($ids as $uid) {
                $this->removeMemberById($team, $uid);
            }

            return [];
        }

        if ($mode === 'replace') {
            foreach (iterator_to_array($team->getUsers(), false) as $existingUser) {
                if (!isset($ids[(string) $existingUser->getId()])) {
                    $team->removeUser($existingUser->getId());
                }
            }
        }

        $added = [];
        foreach ($ids as $uid) {
            $membership = $this->em->getRepository(WorkspaceMembershipEntity::class)->findOneBy([
                'workspace' => $workspace,
                'user' => new Id($uid),
                'status' => WorkspaceMembershipStatus::ACTIVE,
            ]);
            if ($membership === null) {
                continue;
            }
            $user = $membership->getUser();
            $team->addUser($user, WorkspaceMembershipOrigin::SCIM);
            $added[] = $user;
        }

        return $added;
    }

    private function removeMemberById(TeamEntity $team, string $uid): void
    {
        if (!Uuid::isValid($uid)) {
            return;
        }
        $team->removeUser(new Id($uid));
    }

    private function findMembership(WorkspaceEntity $workspace, string $userId): WorkspaceMembershipEntity
    {
        if (!Uuid::isValid($userId)) {
            throw new RuntimeException('Utilisateur introuvable.');
        }
        $membership = $this->em->getRepository(WorkspaceMembershipEntity::class)->findOneBy([
            'workspace' => $workspace,
            'user' => new Id($userId),
        ]);
        if ($membership === null) {
            throw new RuntimeException('Utilisateur introuvable.');
        }

        return $membership;
    }

    private function findTeam(WorkspaceEntity $workspace, string $groupId): TeamEntity
    {
        if (!Uuid::isValid($groupId)) {
            throw new RuntimeException('Groupe introuvable.');
        }
        $team = $this->em->find(TeamEntity::class, new Id($groupId));
        if ($team === null || !$team->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new RuntimeException('Groupe introuvable.');
        }

        return $team;
    }

    /** @param array<string,mixed> $payload */
    private function extractEmail(array $payload): string
    {
        if (is_string($payload['userName'] ?? null) && str_contains($payload['userName'], '@')) {
            return trim($payload['userName']);
        }
        if (is_array($payload['emails'] ?? null)) {
            foreach ($payload['emails'] as $e) {
                if (is_array($e) && is_string($e['value'] ?? null) && str_contains($e['value'], '@')) {
                    return trim($e['value']);
                }
            }
        }

        return '';
    }

    /** The seats bought hold for SCIM as for an invitation: none free, nobody joins or comes back. */
    private function assertSeatFor(WorkspaceEntity $workspace, WorkspaceMembershipRole $role): void
    {
        if (!$workspace->hasRoomForMember($role)) {
            throw new InvalidArgumentException('Plus aucune place libre pour ce rôle dans l’abonnement de l’espace de travail : ajoutez des places pour ce membre.');
        }
    }

    private static function parseScimBool(mixed $value, bool $default = true): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $parsed ?? $default;
    }

    private function hasOtherActiveWorkspaceMembership(UserEntity $user, WorkspaceEntity $currentWorkspace): bool
    {
        if ($user->getRole() === Role::ADMIN) {
            return true;
        }

        return (bool) $this->scope->global(function () use ($user, $currentWorkspace): bool {
            $uidBin = $user->getId()->getValue()->getBytes();
            $wsBin = $currentWorkspace->getId()->getValue()->getBytes();
            $db = $this->em->getConnection();

            // Check other active workspace memberships.
            $otherMember = $db->fetchOne(
                "SELECT 1 FROM workspace_membership WHERE user_id = ? AND workspace_id <> ? AND status = 'active' LIMIT 1",
                [$uidBin, $wsBin],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
            if ($otherMember !== false) {
                return true;
            }

            // Check owned non-personal workspaces (owners have no workspace_membership row for workspaces they own).
            $otherOwner = $db->fetchOne(
                'SELECT 1 FROM workspace WHERE owner_id = ? AND id <> ? AND kind <> \'personal\' LIMIT 1',
                [$uidBin, $wsBin],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
            if ($otherOwner !== false) {
                return true;
            }

            // Check marketplace purchases outside this workspace.
            $hasPurchase = $db->fetchOne(
                "SELECT 1 FROM purchase WHERE user_id = ? AND status = 'paid' LIMIT 1",
                [$uidBin],
                [ParameterType::BINARY],
            );

            return $hasPurchase !== false;
        });
    }

    private function revokeUserCredentials(WorkspaceEntity $workspace, UserEntity $user): void
    {
        $this->workstations?->revokeAllOf($workspace, $user);
        /** @var list<McpTokenEntity> $oauthTokens */
        $oauthTokens = $this->em->getRepository(McpTokenEntity::class)->findBy([
            'workspace' => $workspace,
            'createdBy' => $user,
            'grantType' => McpTokenEntity::GRANT_OAUTH,
        ]);
        foreach ($oauthTokens as $tok) {
            $tok->revoke();
        }
    }

    /** @return array<string,mixed> */
    private function scimOwnerResource(UserEntity $u): array
    {
        $email = $u->getEmail()->value;
        $first = $u->getFirstName()->value;
        $last = $u->getLastName()->value;

        return [
            'schemas' => [self::SCHEMA_USER],
            'id' => (string) $u->getId(),
            'userName' => $email,
            'name' => [
                'givenName' => $first,
                'familyName' => $last,
                'formatted' => trim($first . ' ' . $last),
            ],
            'displayName' => trim($first . ' ' . $last) ?: $email,
            'emails' => [
                ['value' => $email, 'primary' => true],
            ],
            'active' => true,
            'meta' => [
                'resourceType' => 'User',
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function scimUserResource(WorkspaceMembershipEntity $m): array
    {
        $u = $m->getUser();
        $email = $u->getEmail()->value;
        $first = $u->getFirstName()->value;
        $last = $u->getLastName()->value;

        return [
            'schemas' => [self::SCHEMA_USER],
            'id' => (string) $u->getId(),
            'userName' => $email,
            'name' => [
                'givenName' => $first,
                'familyName' => $last,
                'formatted' => trim($first . ' ' . $last),
            ],
            'displayName' => trim($first . ' ' . $last),
            'emails' => [
                ['value' => $email, 'primary' => true],
            ],
            'active' => $m->getStatus() === WorkspaceMembershipStatus::ACTIVE,
            'meta' => [
                'resourceType' => 'User',
                'lastModified' => $m->getUpdatedAt()->format(DATE_ATOM),
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function scimGroupResource(TeamEntity $team): array
    {
        $members = [];
        foreach ($team->getUsers() as $u) {
            $members[] = [
                'value' => (string) $u->getId(),
                'display' => trim($u->getFirstName()->value . ' ' . $u->getLastName()->value) ?: $u->getEmail()->value,
            ];
        }

        return [
            'schemas' => [self::SCHEMA_GROUP],
            'id' => (string) $team->getId(),
            'displayName' => $team->getName()->value,
            'members' => $members,
            'meta' => [
                'resourceType' => 'Group',
            ],
        ];
    }
}
